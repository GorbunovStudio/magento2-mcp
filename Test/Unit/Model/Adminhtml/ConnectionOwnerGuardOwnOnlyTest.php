<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\Adminhtml;

use Magebit\Mcp\Model\Acl\AclChecker;
use Magebit\Mcp\Model\Adminhtml\ConnectionOwnerGuard;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\Acl\Builder as AclBuilder;
use Magento\Framework\AuthorizationInterface;
use Magento\User\Model\User;
use PHPUnit\Framework\TestCase;

/**
 * The Connections page shows a user without the MCP Connections permission their own connections only.
 */
class ConnectionOwnerGuardOwnOnlyTest extends TestCase
{
    public function testUserWithTheMcpConnectionsPermissionIsNotLimited(): void
    {
        self::assertNull($this->guard(5, true)->ownOnlyUserId());
    }

    public function testUserWithoutTheMcpConnectionsPermissionIsLimitedToTheirOwnId(): void
    {
        self::assertSame(5, $this->guard(5, false)->ownOnlyUserId());
    }

    public function testWithoutASignedInUserTheLimitMatchesNoConnection(): void
    {
        self::assertSame(0, $this->guard(null, false)->ownOnlyUserId());
    }

    /**
     * @param int|null $userId
     * @param bool $allowsAllConnections
     * @return ConnectionOwnerGuard
     */
    private function guard(?int $userId, bool $allowsAllConnections): ConnectionOwnerGuard
    {
        // Session::getUser() is a magic getter, which PHPUnit 12 cannot configure on a mock.
        $session = new class ($userId === null ? null : $this->user($userId)) extends Session {
            /**
             * @param User|null $user
             */
            public function __construct(private readonly ?User $user)
            {
            }

            /**
             * @return User|null
             */
            public function getUser()
            {
                return $this->user;
            }
        };
        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => $resource === 'Magebit_Mcp::mcp_tokens' && $allowsAllConnections
        );

        return new ConnectionOwnerGuard(
            $session,
            $authorization,
            $this->createMock(AclChecker::class),
            $this->createMock(AclBuilder::class)
        );
    }

    /**
     * @param int $id
     * @return User
     */
    private function user(int $id): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        return $user;
    }
}
