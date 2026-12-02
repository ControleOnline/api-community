<?php

namespace App\Tests\Service;

use App\Service\McpReadQueryProvider;
use App\Service\McpSafeEntityNormalizer;
use ControleOnline\Service\McpCompanyScopeProviderInterface;
use ControleOnline\Service\WalletService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Super admin (unrestricted scope, app-community#1778): the per-module "my companies" security filter is
 * skipped, but the company scope (every company of the commercial chain) still constrains the query.
 */
final class McpReadQueryProviderSuperAdminTest extends TestCase
{
    public function testSuperAdminSkipsModuleFilterButKeepsCompanyScope(): void
    {
        [$provider, $where, $parameters] = $this->queryWallets(unrestricted: true, filterCalls: 0);

        self::assertContains('IDENTITY(o.people) IN (:mcpCompanies)', $where);
        self::assertSame([1, 3, 30], $parameters['mcpCompanies']);
    }

    public function testRegularUserStillGetsTheModuleFilter(): void
    {
        [, $where] = $this->queryWallets(unrestricted: false, filterCalls: 1);

        self::assertContains('IDENTITY(o.people) IN (:mcpCompanies)', $where);
    }

    /** @return array{0: McpReadQueryProvider, 1: list<string>, 2: array<string, mixed>} */
    private function queryWallets(bool $unrestricted, int $filterCalls): array
    {
        $query = $this->createMock(Query::class);
        $query->method('getArrayResult')->willReturn([]);
        $where = [];
        $parameters = [];
        $qb = $this->getMockBuilder(QueryBuilder::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['select', 'andWhere', 'setParameter', 'orderBy', 'setMaxResults', 'setFirstResult', 'getQuery'])
            ->getMock();
        $qb->method('select')->willReturnSelf();
        $qb->method('andWhere')->willReturnCallback(static function (string $condition) use (&$where, $qb): QueryBuilder {
            $where[] = $condition;
            return $qb;
        });
        $qb->method('setParameter')->willReturnCallback(static function (string $name, mixed $value) use (&$parameters, $qb): QueryBuilder {
            $parameters[$name] = $value;
            return $qb;
        });
        $qb->method('orderBy')->willReturnSelf();
        $qb->method('setMaxResults')->willReturnSelf();
        $qb->method('setFirstResult')->willReturnSelf();
        $qb->method('getQuery')->willReturn($query);

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('createQueryBuilder')->willReturn($qb);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        $wallets = $this->getMockBuilder(WalletService::class)->disableOriginalConstructor()->onlyMethods(['securityFilter'])->getMock();
        $wallets->expects(self::exactly($filterCalls))->method('securityFilter');
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturn($wallets);

        $scope = $unrestricted
            ? new class implements McpCompanyScopeProviderInterface {
                public function isUnrestricted(): bool { return true; }
                public function listForCurrentUser(): array
                {
                    return [['id' => 1, 'name' => 'Main', 'alias' => ''], ['id' => 3, 'name' => 'Gyros', 'alias' => ''], ['id' => 30, 'name' => 'Franquia', 'alias' => '']];
                }
            }
            : new class implements McpCompanyScopeProviderInterface {
                public function isUnrestricted(): bool { return false; }
                public function listForCurrentUser(): array
                {
                    return [['id' => 1, 'name' => 'Main', 'alias' => '']];
                }
            };
        $requestStack = new RequestStack();
        $requestStack->push(new Request());

        $provider = new McpReadQueryProvider($em, $requestStack, $container, $scope, 'America/Sao_Paulo',
            new McpSafeEntityNormalizer($this->createMock(NormalizerInterface::class)));
        $provider->query('wallets', []);

        return [$provider, $where, $parameters];
    }
}
