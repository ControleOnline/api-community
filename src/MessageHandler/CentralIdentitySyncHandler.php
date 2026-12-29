<?php

namespace App\MessageHandler;

use App\Message\CentralIdentitySyncMessage;
use App\Sso\CentralIdentitySync;
use App\Sso\CentralSsoRejected;
use App\Sso\CentralSsoUnavailable;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Queue side of the tenant → central sync (api-community#1064). Only HTTP: it never touches the tenant
 * database, so it does not depend on which tenant the worker is serving.
 *  - central login down (network/5xx/429): recoverable, messenger retries with its retry strategy;
 *  - refused (401/403/422): unrecoverable, logged; the periodic reconciliation reports the divergence.
 */
#[AsMessageHandler]
final class CentralIdentitySyncHandler
{
    public function __construct(private CentralIdentitySync $sync, private LoggerInterface $logger) {}

    public function __invoke(CentralIdentitySyncMessage $message): void
    {
        $userId = (int) ($message->user['legacy_user_id'] ?? 0);
        try {
            $outcome = $message->operation === CentralIdentitySyncMessage::REVOKE
                ? $this->sync->revoke($message->tenantHost, $userId, $message->actor)
                : $this->sync->upsert($message->tenantHost, $message->user, $message->actor);
            $this->logger->info('Central login sync {outcome} for tenant user {user}.', ['outcome' => $outcome, 'user' => $userId, 'tenant' => $message->tenantHost]);
        } catch (CentralSsoUnavailable $e) {
            throw new RecoverableMessageHandlingException($e->getMessage(), 0, $e);
        } catch (CentralSsoRejected | \LogicException $e) {
            $this->logger->warning('Central login sync refused for tenant user {user}: {reason}', ['user' => $userId, 'tenant' => $message->tenantHost, 'reason' => $e->getMessage()]);
            throw new UnrecoverableMessageHandlingException($e->getMessage(), 0, $e);
        }
    }
}
