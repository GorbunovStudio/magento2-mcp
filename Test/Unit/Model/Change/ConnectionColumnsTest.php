<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\Change;

use Magebit\Mcp\Api\Data\TokenInterface;
use Magebit\Mcp\Model\Auth\AuthenticatedContext;
use Magebit\Mcp\Model\Auth\AuthenticatedContextProvider;
use Magebit\Mcp\Model\Change\ConnectionColumns;
use Magebit\Mcp\Model\OAuth\ClientRepository;
use Magento\User\Model\User;
use PHPUnit\Framework\TestCase;

class ConnectionColumnsTest extends TestCase
{
    public function testAdminCreatedTokenIsLabelledByItsName(): void
    {
        $token = $this->createMock(TokenInterface::class);
        $token->method('getOAuthClientId')->willReturn(null);
        $token->method('getId')->willReturn(7);
        $token->method('getName')->willReturn('Support laptop');
        $user = $this->getMockBuilder(User::class)->disableOriginalConstructor()->getMock();
        $user->method('getId')->willReturn(5);
        $user->method('getUsername')->willReturn('jdoe');
        $provider = new AuthenticatedContextProvider();
        $provider->set(new AuthenticatedContext($token, $user));

        $columns = (new ConnectionColumns($provider, $this->createMock(ClientRepository::class)))->get();

        self::assertNull($columns['oauth_client_id']);
        self::assertSame('Admin token: Support laptop', $columns['client_name']);
        self::assertSame(7, $columns['token_id']);
    }
}
