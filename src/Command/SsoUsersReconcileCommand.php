<?php

declare(strict_types=1);

namespace App\Command;

use App\Sso\CentralIdentitySync;
use App\Sso\CentralSsoClient;
use App\Sso\CentralSsoRejected;
use App\Sso\TenantUserDirectory;
use ControleOnline\Service\DatabaseSwitchService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Periodic reconciliation tenant ↔ central login (api-community#1064, SSO 4/5).
 *
 *   php bin/console sso:users:reconcile --domain=<app host>          # report only (safe for the cron screen)
 *   php bin/console sso:users:reconcile --domain=<app host> --apply  # fix, then report again
 *
 * The cron runner (api-platform-common) passes --domain once per tenant database. Report only never writes.
 * --apply registers the users missing in the central login (legacy users created straight in the tenant;
 * a new real e-mail gets the central INVITE e-mail, so run it per tenant in the agreed window), revokes the
 * links of deleted users and fixes status/person; e-mail divergences and `review` links stay for a person.
 */
#[AsCommand(name: 'sso:users:reconcile', description: 'Compare the tenant users with the central login (auth.controleonline.com) and optionally fix the divergences (api-community#1064)')]
final class SsoUsersReconcileCommand extends Command
{
    public function __construct(
        private CentralSsoClient $client,
        private CentralIdentitySync $sync,
        private TenantUserDirectory $directory,
        private ?DatabaseSwitchService $databases = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('domain', null, InputOption::VALUE_REQUIRED, 'App host of the tenant (an alias resolves to its canonical tenant host)')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Fix the divergences the tenant owns, then report again');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $domain = trim((string) $input->getOption('domain'));
        $host = $this->client->keys()->canonicalFor($domain);
        if ($host === null) {
            $output->writeln(sprintf('<comment>Tenant "%s" has no central login key (SSO_TENANT_KEYS): nothing to reconcile.</comment>', $domain));

            return Command::SUCCESS;
        }
        if ($this->multiTenancy() && $this->databases !== null) {
            $this->databases->switchDatabaseByDomain($domain);
        }
        $users = $this->directory->all();
        $report = $this->reconcile($host, $users);
        $this->print($output, $host, 'before', $report);
        if (!$input->getOption('apply') || $report['divergences'] === 0) {
            return Command::SUCCESS;
        }
        $this->apply($output, $host, $users, $report['report']);
        $after = $this->reconcile($host, $users);
        $this->print($output, $host, 'after', $after);

        return $after['divergences'] === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /** @param array<int,array<string,mixed>> $users */
    private function reconcile(string $host, array $users): array
    {
        [$code, $body] = $this->client->reconcile($host, [
            'actor' => 'reconcile',
            'users' => array_values(array_map(static fn (array $u): array => [
                'legacy_user_id' => $u['legacy_user_id'],
                'login' => $u['login'],
                'email' => $u['email'],
                'people_id' => $u['people_id'],
                'active' => $u['active'],
            ], $users)),
        ]);
        if ($code !== 200 || !isset($body['divergences'], $body['report'])) {
            throw new \RuntimeException(sprintf('Central login refused the reconciliation (%d, %s).', $code, (string) ($body['status'] ?? '?')));
        }

        return $body;
    }

    /**
     * @param array<int,array<string,mixed>> $users
     * @param array<string,list<mixed>> $report
     */
    private function apply(OutputInterface $output, string $host, array $users, array $report): void
    {
        $toUpsert = array_merge(
            $report['missing'] ?? [],
            array_column($report['status_mismatch'] ?? [], 'legacy_user_id'),
            $report['people_mismatch'] ?? []
        );
        $done = ['registered' => 0, 'synced' => 0, 'revoked' => 0, 'skipped' => 0, 'refused' => 0];
        $run = function (int $id, callable $call) use (&$done, $output, $host): void {
            try {
                ++$done[$call()];
            } catch (CentralSsoRejected $e) {
                ++$done['refused']; // one bad user (e.g. invalid e-mail) never stops the others
                $output->writeln(sprintf('<comment>[%s] user %d: %s</comment>', $host, $id, $e->getMessage()));
            }
        };
        foreach (array_unique(array_map('intval', $toUpsert)) as $id) {
            if (isset($users[$id])) {
                $run($id, fn (): string => $this->sync->upsert($host, $users[$id], 'reconcile'));
            }
        }
        foreach (array_map('intval', $report['orphan'] ?? []) as $id) {
            $run($id, fn (): string => $this->sync->revoke($host, $id, 'reconcile'));
        }
        $output->writeln(sprintf('[%s] applied: %s', $host, json_encode($done, JSON_THROW_ON_ERROR)));
    }

    private function print(OutputInterface $output, string $host, string $label, array $result): void
    {
        $counts = array_map(static fn ($ids): int => is_array($ids) ? count($ids) : 0, $result['report']);
        $output->writeln(sprintf(
            '[%s] %s: users=%d linked=%d divergences=%d pending_review=%d %s',
            $host,
            $label,
            (int) ($result['users'] ?? 0),
            (int) ($result['linked_users'] ?? 0),
            (int) $result['divergences'],
            (int) ($result['pending_review'] ?? 0),
            json_encode($counts, JSON_THROW_ON_ERROR)
        ));
        if ($output->isVerbose()) {
            $output->writeln(json_encode($result['report'], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        }
    }

    private function multiTenancy(): bool
    {
        $flag = $_ENV['MULTI_TENANCY'] ?? $_SERVER['MULTI_TENANCY'] ?? getenv('MULTI_TENANCY');

        return !in_array(strtolower(trim((string) $flag)), ['', '0', 'false'], true);
    }
}
