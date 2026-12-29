<?php

namespace App\Tests\Sso;

use App\Sso\TenantKeyRing;
use PHPUnit\Framework\TestCase;

/** api-community#1064: tenant keys of the central login, with aliases of the same tenant database. */
final class TenantKeyRingTest extends TestCase
{
    public function testPlainAndAliasedEntries(): void
    {
        $a = str_repeat('a', 40);
        $b = str_repeat('b', 40);
        $ring = new TenantKeyRing(json_encode(['ERP.A.example' => $a, 'erp.b.example' => ['key' => $b, 'aliases' => ['B.example', 'bad host']]]));

        self::assertSame('erp.a.example', $ring->canonicalFor('erp.a.example'));
        self::assertSame('erp.b.example', $ring->canonicalFor(' b.example '));
        self::assertSame($b, $ring->keyFor('erp.b.example'));
        self::assertNull($ring->keyFor('b.example')); // an alias has no key of its own
        self::assertSame(['erp.a.example', 'erp.b.example'], $ring->hosts());
    }

    public function testWithoutAValidKeyTheTenantDoesNotSync(): void
    {
        self::assertNull((new TenantKeyRing(''))->canonicalFor('erp.a.example'));
        self::assertNull((new TenantKeyRing('not json'))->canonicalFor('erp.a.example'));
        self::assertNull((new TenantKeyRing(json_encode(['erp.a.example' => 'short'])))->canonicalFor('erp.a.example'));
        self::assertNull((new TenantKeyRing(json_encode(['erp.a.example' => str_repeat('a', 40)])))->canonicalFor(null));
        self::assertNull((new TenantKeyRing(json_encode(['erp.a.example' => str_repeat('a', 40)])))->canonicalFor('other.example'));
    }
}
