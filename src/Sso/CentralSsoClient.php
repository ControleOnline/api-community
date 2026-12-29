<?php

namespace App\Sso;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Server-to-server calls from this tenant API to auth.controleonline.com (api-community#1064):
 * POST /sso/register, /sso/sync and /sso/reconcile, with the tenant key as Bearer.
 *
 * Network errors, 5xx and 429 throw CentralSsoUnavailable (retry later); any other answer is returned as
 * [status code, body] for the caller to decide. The key never goes to a log or an exception message.
 */
class CentralSsoClient
{
    private TenantKeyRing $keys;

    public function __construct(
        private HttpClientInterface $http,
        #[Autowire(env: 'default::SSO_TENANT_KEYS')]
        ?string $tenantKeys = null,
        #[Autowire(env: 'default::SSO_AUTH_URL')]
        private ?string $authUrl = null,
    ) {
        $this->keys = new TenantKeyRing((string) $tenantKeys);
        $this->authUrl = rtrim((string) ($authUrl ?: 'https://auth.controleonline.com'), '/');
    }

    public function keys(): TenantKeyRing
    {
        return $this->keys;
    }

    /** @return array{0:int,1:array<string,mixed>} */
    public function register(string $tenantHost, array $body): array
    {
        return $this->post('/sso/register', $tenantHost, $body);
    }

    /** @return array{0:int,1:array<string,mixed>} */
    public function sync(string $tenantHost, array $body): array
    {
        return $this->post('/sso/sync', $tenantHost, $body);
    }

    /** @return array{0:int,1:array<string,mixed>} */
    public function reconcile(string $tenantHost, array $body): array
    {
        return $this->post('/sso/reconcile', $tenantHost, $body);
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function post(string $path, string $tenantHost, array $body): array
    {
        $key = $this->keys->keyFor($tenantHost);
        if ($key === null) {
            throw new \LogicException(sprintf('No central login key for tenant "%s".', $tenantHost));
        }
        try {
            $response = $this->http->request('POST', $this->authUrl . $path, [
                'headers' => ['Authorization' => 'Bearer ' . $key, 'Accept' => 'application/json'],
                'json' => ['tenant_host' => $tenantHost] + $body,
                'timeout' => 20,
            ]);
            $code = $response->getStatusCode();
            $data = $code >= 500 || $code === 429 ? [] : $response->toArray(false);
        } catch (ExceptionInterface $e) {
            throw new CentralSsoUnavailable(sprintf('Central login unreachable on %s.', $path), 0, $e);
        }
        if ($code >= 500 || $code === 429) {
            throw new CentralSsoUnavailable(sprintf('Central login answered %d on %s.', $code, $path));
        }

        return [$code, $data];
    }
}
