<?php

namespace App\Message;

/**
 * One tenant user to bring in step with the central login (api-community#1064). Async (messenger `async`
 * transport): the tenant write never waits for, nor fails because of, auth.controleonline.com.
 *
 * `operation`: `upsert` (created/changed: register when unknown, else sync status/person/companies) or
 * `revoke` (user deleted in the tenant). `user` is the TenantUserDirectory snapshot taken at the write.
 */
final class CentralIdentitySyncMessage
{
    public const UPSERT = 'upsert';
    public const REVOKE = 'revoke';

    /** @param array<string,mixed> $user */
    public function __construct(
        public string $tenantHost,
        public string $operation,
        public array $user,
        public string $actor = 'system',
    ) {}
}
