<?php

namespace App\Tests\Sso;

use App\Message\CentralIdentitySyncMessage;
use App\MessageHandler\CentralIdentitySyncHandler;
use App\Sso\CentralIdentitySync;
use App\Sso\CentralSsoClient;
use App\Sso\CentralSsoUnavailable;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * api-community#1064 (SSO 4/5): a user created in the tenant is born in the central login; a change syncs;
 * deletion revokes; the central login down is retried, a refusal is not.
 */
final class CentralIdentitySyncTest extends TestCase
{
    private const HOST = 'erp.a.example';

    /** @var list<array{method:string,url:string,body:array,auth:string}> */
    private array $calls = [];

    private function sync(MockResponse ...$responses): CentralIdentitySync
    {
        $queue = $responses;
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$queue): MockResponse {
            $headers = implode("\n", $options['headers'] ?? []);
            preg_match('/Authorization: (.*)/i', $headers, $m);
            $this->calls[] = ['method' => $method, 'url' => $url, 'body' => json_decode($options['body'], true), 'auth' => $m[1] ?? ''];

            return array_shift($queue);
        });

        return new CentralIdentitySync(new CentralSsoClient($http, json_encode([self::HOST => str_repeat('k', 40)]), 'https://s-auth.example/'));
    }

    private static function json(array $body, int $code = 200): MockResponse
    {
        return new MockResponse(json_encode($body), ['http_code' => $code]);
    }

    private static function user(bool $active = true): array
    {
        return ['legacy_user_id' => 10, 'login' => 'ana@x.com', 'email' => 'ana@x.com', 'people_id' => 100, 'active' => $active,
            'roles' => ['owner'], 'companies' => [['people_id' => 5, 'role' => 'owner']]];
    }

    public function testNewUserIsRegisteredInTheCentralLogin(): void
    {
        $sync = $this->sync(self::json(['status' => 'not_found'], 404), self::json(['status' => 'created', 'invited' => true]));

        self::assertSame('registered', $sync->upsert(self::HOST, self::user(), 'user:7'));
        self::assertSame('https://s-auth.example/sso/sync', $this->calls[0]['url']);
        self::assertSame(['tenant_host' => self::HOST, 'legacy_user_id' => 10, 'status' => 'active', 'people_id' => 100, 'roles' => ['owner'],
            'companies' => [['people_id' => 5, 'role' => 'owner']], 'actor' => 'user:7'], $this->calls[0]['body']);
        self::assertSame('https://s-auth.example/sso/register', $this->calls[1]['url']);
        self::assertSame('ana@x.com', $this->calls[1]['body']['login']);
        self::assertArrayNotHasKey('password', $this->calls[1]['body']); // a tenant password never reaches the central login
        self::assertSame('Bearer ' . str_repeat('k', 40), $this->calls[1]['auth']);
    }

    public function testKnownUserIsSyncedAndDisabledPersonIsRevoked(): void
    {
        $sync = $this->sync(self::json(['status' => 'ok', 'link_status' => 'revoked']));

        self::assertSame('synced', $sync->upsert(self::HOST, self::user(false), 'system'));
        self::assertSame('revoked', $this->calls[0]['body']['status']);
        self::assertCount(1, $this->calls);
    }

    public function testInactiveUserUnknownCentrallyIsNotCreated(): void
    {
        $sync = $this->sync(self::json(['status' => 'not_found'], 404));

        self::assertSame('skipped', $sync->upsert(self::HOST, self::user(false), 'system'));
        self::assertCount(1, $this->calls);
    }

    public function testDeletedUserIsRevokedIdempotently(): void
    {
        $sync = $this->sync(self::json(['status' => 'ok', 'changed' => 1]), self::json(['status' => 'not_found'], 404));

        self::assertSame('revoked', $sync->revoke(self::HOST, 10, 'user:7'));
        self::assertSame('skipped', $sync->revoke(self::HOST, 10, 'user:7'));
        self::assertSame(['tenant_host' => self::HOST, 'legacy_user_id' => 10, 'status' => 'revoked', 'actor' => 'user:7'], $this->calls[0]['body']);
    }

    public function testCentralLoginDownIsRetriedRefusalIsNot(): void
    {
        $handler = new CentralIdentitySyncHandler($this->sync(new MockResponse('', ['http_code' => 503])), new NullLogger());
        try {
            $handler(new CentralIdentitySyncMessage(self::HOST, CentralIdentitySyncMessage::UPSERT, self::user()));
            self::fail('expected a retry');
        } catch (RecoverableMessageHandlingException $e) {
            self::assertInstanceOf(CentralSsoUnavailable::class, $e->getPrevious());
        }

        $handler = new CentralIdentitySyncHandler($this->sync(self::json(['status' => 'denied'], 403)), new NullLogger());
        $this->expectException(UnrecoverableMessageHandlingException::class);
        $handler(new CentralIdentitySyncMessage(self::HOST, CentralIdentitySyncMessage::REVOKE, ['legacy_user_id' => 10]));
    }

    public function testNetworkErrorIsRetried(): void
    {
        $sync = $this->sync(new MockResponse('', ['error' => 'connection refused']));

        $this->expectException(CentralSsoUnavailable::class);
        $sync->upsert(self::HOST, self::user(), 'system');
    }
}
