<?php

namespace App\Sso;

/**
 * Applies one tenant user to the central login (api-community#1064). Shared by the queue handler and the
 * reconciliation `--apply`, so both follow the same rules:
 *
 *  - upsert: POST /sso/sync with the current status, person, roles and companies. Unknown in the central
 *    login (404) and active = POST /sso/register (a new real e-mail is INVITED by the central login; a tenant
 *    password is never sent). An inactive user that never reached the central login is not created.
 *  - revoke: POST /sso/sync status=revoked; unknown = nothing to cut.
 *
 * Both are idempotent, so a retried message or a second reconciliation changes nothing.
 * Returns the outcome (`registered`, `synced`, `revoked`, `skipped`); throws CentralSsoUnavailable to be
 * retried and CentralSsoRejected when the central login refuses the call (key/config problem).
 */
class CentralIdentitySync
{
    public function __construct(private CentralSsoClient $client) {}

    /** @param array<string,mixed> $user TenantUserDirectory snapshot */
    public function upsert(string $tenantHost, array $user, string $actor): string
    {
        [$code, $body] = $this->client->sync($tenantHost, [
            'legacy_user_id' => $user['legacy_user_id'],
            'status' => $user['active'] ? 'active' : 'revoked',
            'people_id' => $user['people_id'],
            'roles' => $user['roles'],
            'companies' => $user['companies'],
            'actor' => $actor,
        ]);
        if ($code === 404) {
            if (!$user['active']) {
                return 'skipped';
            }
            [$code, $body] = $this->client->register($tenantHost, [
                'login' => $user['login'],
                'email' => $user['email'],
                'legacy_user_id' => $user['legacy_user_id'],
                'people_id' => $user['people_id'],
                'roles' => $user['roles'],
                'companies' => $user['companies'],
            ]);
            self::assertOk($code, $body, 'register');

            return 'registered';
        }
        self::assertOk($code, $body, 'sync');

        return 'synced';
    }

    public function revoke(string $tenantHost, int $legacyUserId, string $actor): string
    {
        [$code, $body] = $this->client->sync($tenantHost, ['legacy_user_id' => $legacyUserId, 'status' => 'revoked', 'actor' => $actor]);
        if ($code === 404) {
            return 'skipped';
        }
        self::assertOk($code, $body, 'sync');

        return 'revoked';
    }

    private static function assertOk(int $code, array $body, string $call): void
    {
        if ($code !== 200) {
            throw new CentralSsoRejected(sprintf('Central login refused %s (%d, %s).', $call, $code, (string) ($body['status'] ?? '?')));
        }
    }
}
