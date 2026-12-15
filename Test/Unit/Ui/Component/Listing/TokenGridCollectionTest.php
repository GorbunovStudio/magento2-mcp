<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Ui\Component\Listing;

use Magebit\Mcp\Model\Adminhtml\ConnectionOwnerGuard;
use Magebit\Mcp\Ui\Component\Listing\TokenGridCollection;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class TokenGridCollectionTest extends TestCase
{
    public function testTheGridNeverSelectsTheTokenHash(): void
    {
        self::assertSame(
            ['id', 'admin_user_id', 'name', 'scopes_json', 'revoked_at'],
            TokenGridCollection::visibleColumns(
                ['id', 'admin_user_id', 'name', 'token_hash', 'scopes_json', 'revoked_at']
            )
        );
    }

    public function testAnOwnOnlyUserSeesOnlyTheirOwnConnections(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('where')->with('main_table.admin_user_id = ?', 5);

        $this->renderFilters($this->guard(5), $select);
    }

    public function testAUserWithTheConnectionsPermissionIsNotFiltered(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::never())->method('where');

        $this->renderFilters($this->guard(null), $select);
    }

    /**
     * @param int|null $ownOnlyUserId
     * @return ConnectionOwnerGuard
     */
    private function guard(?int $ownOnlyUserId): ConnectionOwnerGuard
    {
        $guard = $this->createMock(ConnectionOwnerGuard::class);
        $guard->method('ownOnlyUserId')->willReturn($ownOnlyUserId);
        return $guard;
    }

    /**
     * The collection's constructor needs a database connection, so the filter hook runs on an instance made
     * without it.
     *
     * @param ConnectionOwnerGuard $guard
     * @param Select $select
     * @return void
     */
    private function renderFilters(ConnectionOwnerGuard $guard, Select $select): void
    {
        $reflection = new ReflectionClass(TokenGridCollection::class);
        $collection = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('ownerGuard')->setValue($collection, $guard);
        (new ReflectionClass(AbstractDb::class))->getProperty('_select')->setValue($collection, $select);
        $reflection->getMethod('_renderFiltersBefore')->invoke($collection);
    }
}
