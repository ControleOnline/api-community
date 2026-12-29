<?php

namespace App\EventListener;

use App\Message\CentralIdentitySyncMessage;
use App\Sso\CentralSsoClient;
use App\Sso\TenantUserDirectory;
use ControleOnline\Entity\People;
use ControleOnline\Entity\PeopleLink;
use ControleOnline\Entity\User;
use ControleOnline\Service\DomainService;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * "A new user is born in the central login" (api-community#1064, SSO 4/5): every write that changes what the
 * central login knows about a tenant user queues a CentralIdentitySyncMessage after the flush.
 *
 *  - users: created / login or person changed → upsert; deleted → revoke;
 *  - people: `enable` changed → upsert every user of that natural person (disable cuts, enable restores);
 *  - people_link: created / changed / deleted → upsert the users of that person (companies and roles).
 *
 * Fail-open for the tenant: a tenant without a key (SSO_TENANT_KEYS) does not sync, and a queue error is only
 * logged; the periodic reconciliation (sso:users:reconcile) reports and fixes whatever was missed.
 */
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
#[AsDoctrineListener(event: Events::preRemove)]
#[AsDoctrineListener(event: Events::postFlush)]
final class CentralIdentitySyncListener
{
    /** @var array<int,true> */
    private array $users = [];
    /** @var array<int,true> */
    private array $people = [];
    /** @var array<int,true> */
    private array $removed = [];

    public function __construct(
        private CentralSsoClient $client,
        private TenantUserDirectory $directory,
        private DomainService $domains,
        private MessageBusInterface $bus,
        private TokenStorageInterface $tokens,
        private LoggerInterface $logger,
    ) {}

    public function postPersist(PostPersistEventArgs $args): void
    {
        $entity = $args->getObject();
        if (!$entity instanceof People) { // a brand-new person has no user yet
            $this->track($entity);
        }
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $entity = $args->getObject();
        $changes = $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($entity);
        // Password, api key, timezone… do not change the central link: no call for them.
        if ($entity instanceof User && !array_intersect(['username', 'people'], array_keys($changes))) {
            return;
        }
        if ($entity instanceof People && !array_key_exists('enable', $changes)) {
            return;
        }
        $this->track($entity);
    }

    public function preRemove(PreRemoveEventArgs $args): void
    {
        $entity = $args->getObject();
        if ($entity instanceof User && $entity->getId() !== null) {
            $this->removed[$entity->getId()] = true; // the id is gone after the delete
            unset($this->users[$entity->getId()]);

            return;
        }
        if ($entity instanceof PeopleLink) {
            $this->track($entity);
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        if ($this->users === [] && $this->people === [] && $this->removed === []) {
            return;
        }
        [$users, $people, $removed] = [array_keys($this->users), array_keys($this->people), array_keys($this->removed)];
        $this->users = $this->people = $this->removed = [];
        try {
            $host = $this->client->keys()->canonicalFor($this->domains->getDomain());
            if ($host === null) {
                return; // this tenant does not sync with the central login yet
            }
            $actor = $this->actor();
            $snapshots = $this->directory->byUserIds($users) + $this->directory->byPeopleIds($people);
            foreach ($snapshots as $id => $user) {
                if (!in_array($id, $removed, true)) {
                    $this->bus->dispatch(new CentralIdentitySyncMessage($host, CentralIdentitySyncMessage::UPSERT, $user, $actor));
                }
            }
            foreach ($removed as $id) {
                $this->bus->dispatch(new CentralIdentitySyncMessage($host, CentralIdentitySyncMessage::REVOKE, ['legacy_user_id' => $id], $actor));
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Central login sync not queued: {reason}', ['reason' => $e->getMessage(), 'users' => $users, 'people' => $people, 'removed' => $removed]);
        }
    }

    private function track(object $entity): void
    {
        if ($entity instanceof User && $entity->getId() !== null) {
            $this->users[$entity->getId()] = true;
        } elseif ($entity instanceof People && $entity->getId() !== null) {
            $this->people[(int) $entity->getId()] = true;
        } elseif ($entity instanceof PeopleLink && $entity->getPeople() instanceof People && $entity->getPeople()->getId() !== null) {
            $this->people[(int) $entity->getPeople()->getId()] = true;
        }
    }

    /** Who made the change, for the central audit (the auth side prefixes the tenant host). */
    private function actor(): string
    {
        $user = $this->tokens->getToken()?->getUser();

        return $user instanceof User ? 'user:' . $user->getId() : 'system';
    }
}
