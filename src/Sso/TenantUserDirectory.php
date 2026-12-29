<?php

namespace App\Sso;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * What the central login needs to know about the users of THIS tenant database (api-community#1064):
 * one snapshot per `users` row, read with plain SQL so the Doctrine listener, the queue handler and the
 * reconciliation command all build exactly the same payload.
 *
 * Snapshot: {legacy_user_id, login, email, people_id, active, roles, companies}
 *  - `active` = the natural person is enabled (`people.enable`); a disabled person loses central access.
 *  - `companies` = enabled people_link rows of the person; Auth keeps only operable roles (a customer or
 *    provider of the commercial chain never becomes an operable company).
 */
class TenantUserDirectory
{
    /** Same order as App\Sso\OperableRole on the auth side: the first operable role wins. */
    private const ROLE_ORDER = ['owner', 'director', 'manager', 'admin', 'employee', 'salesman', 'franchisee', 'courier', 'professor'];

    public function __construct(private Connection $connection) {}

    /**
     * @param list<int> $userIds
     * @return array<int,array<string,mixed>> keyed by legacy user id
     */
    public function byUserIds(array $userIds): array
    {
        return $userIds === [] ? [] : $this->load('u.id IN (:ids)', ['ids' => array_values(array_unique($userIds))]);
    }

    /**
     * @param list<int> $peopleIds
     * @return array<int,array<string,mixed>>
     */
    public function byPeopleIds(array $peopleIds): array
    {
        return $peopleIds === [] ? [] : $this->load('u.people_id IN (:ids)', ['ids' => array_values(array_unique($peopleIds))]);
    }

    /** @return array<int,array<string,mixed>> */
    public function all(): array
    {
        return $this->load('1 = 1', []);
    }

    /** @return array<int,array<string,mixed>> */
    private function load(string $where, array $params): array
    {
        $types = isset($params['ids']) ? ['ids' => ArrayParameterType::INTEGER] : [];
        $rows = $this->connection->fetchAllAssociative(
            'SELECT u.id, u.username, u.people_id, p.enable,
                    (SELECT e.email FROM email e WHERE e.people_id = u.people_id ORDER BY e.id LIMIT 1) AS email
               FROM users u JOIN people p ON p.id = u.people_id
              WHERE ' . $where . ' ORDER BY u.id',
            $params,
            $types
        );
        $links = $this->links(array_values(array_unique(array_map(static fn (array $r): int => (int) $r['people_id'], $rows))));
        $out = [];
        foreach ($rows as $row) {
            $peopleId = (int) $row['people_id'];
            $companies = $links[$peopleId] ?? [];
            $out[(int) $row['id']] = [
                'legacy_user_id' => (int) $row['id'],
                'login' => trim((string) $row['username']),
                'email' => trim((string) ($row['email'] ?? '')),
                'people_id' => $peopleId,
                'active' => (bool) $row['enable'],
                'roles' => array_values(array_unique(array_column($companies, 'role'))),
                'companies' => $companies,
            ];
        }

        return $out;
    }

    /**
     * Enabled links of each person to a company, the most powerful role first.
     * @param list<int> $peopleIds
     * @return array<int,list<array{people_id:int,role:string}>>
     */
    private function links(array $peopleIds): array
    {
        if ($peopleIds === []) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT people_id, company_id, link_type FROM people_link
              WHERE enable = 1 AND company_id IS NOT NULL AND link_type IS NOT NULL AND people_id IN (:ids)
              ORDER BY people_id, company_id',
            ['ids' => $peopleIds],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $out = [];
        foreach ($rows as $row) {
            // link_type is a MySQL SET: one row may carry several roles ("employee,salesman")
            foreach (explode(',', strtolower((string) $row['link_type'])) as $role) {
                $out[(int) $row['people_id']][] = ['people_id' => (int) $row['company_id'], 'role' => trim($role)];
            }
        }
        foreach ($out as &$companies) {
            usort($companies, static fn (array $a, array $b): int => [self::rank($a['role']), $a['people_id']] <=> [self::rank($b['role']), $b['people_id']]);
        }

        return $out;
    }

    private static function rank(string $role): int
    {
        $index = array_search($role, self::ROLE_ORDER, true);

        return $index === false ? count(self::ROLE_ORDER) : $index;
    }
}
