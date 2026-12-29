<?php

namespace App\Sso;

/**
 * Tenant keys of the central login (api-community#1064, SSO 4/5), read from SSO_TENANT_KEYS:
 *
 *   {"erp.a.example": "<key>", "erp.b.example": {"key": "<key>", "aliases": ["b.example"]}}
 *
 * The key of each tenant is the one auth.controleonline.com holds for it in SSO_SERVICE_KEYS. `aliases` are other
 * app hosts of the SAME tenant database: they all sync under the canonical host, so one tenant never splits its
 * users in two. A tenant without a key does not sync (the tenant keeps working; the reconciliation catches up
 * once the key is configured). Keys shorter than 32 bytes are ignored, as on the auth side.
 */
final class TenantKeyRing
{
    private const MIN_KEY_BYTES = 32;

    /** @var array<string,string> canonical host => key */
    private array $keys = [];
    /** @var array<string,string> any host => canonical host */
    private array $canonical = [];

    public function __construct(string $json = '')
    {
        $map = json_decode($json, true);
        foreach (is_array($map) ? $map : [] as $host => $entry) {
            $host = self::host((string) $host);
            $key = is_array($entry) ? ($entry['key'] ?? null) : $entry;
            if ($host === null || !is_string($key) || strlen($key) < self::MIN_KEY_BYTES) {
                continue;
            }
            $this->keys[$host] = $key;
            $this->canonical[$host] = $host;
            foreach (is_array($entry) && is_array($entry['aliases'] ?? null) ? $entry['aliases'] : [] as $alias) {
                $alias = self::host((string) $alias);
                if ($alias !== null && !isset($this->keys[$alias])) {
                    $this->canonical[$alias] = $host;
                }
            }
        }
    }

    /** Canonical tenant host of an app host, null when the tenant has no key (sync off). */
    public function canonicalFor(?string $host): ?string
    {
        $host = self::host((string) $host);

        return $host === null ? null : ($this->canonical[$host] ?? null);
    }

    public function keyFor(string $canonicalHost): ?string
    {
        return $this->keys[strtolower($canonicalHost)] ?? null;
    }

    /** @return list<string> */
    public function hosts(): array
    {
        return array_keys($this->keys);
    }

    private static function host(string $value): ?string
    {
        $value = strtolower(trim($value));

        return preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $value) === 1 ? $value : null;
    }
}
