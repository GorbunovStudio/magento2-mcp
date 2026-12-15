<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Controller\Adminhtml\Token;

use Magebit\Mcp\Controller\Adminhtml\Token\Revoke;
use Magebit\Mcp\Model\Adminhtml\ConnectionOwnerGuard;
use Magebit\Mcp\Model\Adminhtml\ConnectionStatus;
use Magebit\Mcp\Model\OAuth\RefreshTokenRepository;
use Magebit\Mcp\Model\Token;
use Magebit\Mcp\Model\TokenRepository;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A single revoke confirms only a connection it ended, and a user without the MCP Connections permission revokes
 * only their own.
 */
class RevokeTest extends TestCase
{
    /**
     * @phpstan-var ManagerInterface&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private ManagerInterface&MockObject $messages;

    /**
     * @phpstan-var TokenRepository&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private TokenRepository&MockObject $tokens;

    protected function setUp(): void
    {
        $this->messages = $this->createMock(ManagerInterface::class);
        $this->tokens = $this->createMock(TokenRepository::class);
    }

    public function testAnActiveConnectionIsRevokedAndConfirmed(): void
    {
        $token = $this->token(7, 5, false, 'Claude');
        $this->tokens->method('getById')->with(7)->willReturn($token);
        $this->tokens->expects(self::once())->method('revoke')->with(7)->willReturn($token);
        $this->messages->expects(self::once())->method('addSuccessMessage')
            ->with(self::stringContains('Claude'));
        $this->messages->expects(self::never())->method('addErrorMessage');

        $this->controller(null)->execute();
    }

    public function testARowRenewedOrRevokedMeanwhileIsReportedNotConfirmed(): void
    {
        $this->tokens->method('getById')->with(7)->willReturn($this->token(7, 5, true, 'Claude'));
        $this->tokens->expects(self::never())->method('revoke');
        $this->messages->expects(self::never())->method('addSuccessMessage');
        $this->messages->expects(self::once())->method('addErrorMessage')
            ->with(self::stringContains('renewed or revoked after the list was loaded'));

        $this->controller(null)->execute();
    }

    public function testAnOwnOnlyUserCannotRevokeAnotherUsersConnection(): void
    {
        $this->tokens->method('getById')->with(7)->willReturn($this->token(7, 5, false, 'Claude'));
        $this->tokens->expects(self::never())->method('revoke');
        $this->messages->expects(self::never())->method('addSuccessMessage');
        $this->messages->expects(self::once())->method('addErrorMessage')->with(self::stringContains('not found'));

        $this->controller(6)->execute();
    }

    public function testAnOwnOnlyUserRevokesTheirOwnConnection(): void
    {
        $token = $this->token(7, 5, false, 'Claude');
        $this->tokens->method('getById')->with(7)->willReturn($token);
        $this->tokens->expects(self::once())->method('revoke')->with(7)->willReturn($token);
        $this->messages->expects(self::once())->method('addSuccessMessage');

        $this->controller(5)->execute();
    }

    public function testAnExpiredConnectionWithNothingToRenewItIsReportedNotConfirmed(): void
    {
        $this->tokens->method('getById')->with(7)->willReturn($this->token(7, 5, false, 'Claude', true));
        $this->tokens->expects(self::never())->method('revoke');
        $this->messages->expects(self::never())->method('addSuccessMessage');
        $this->messages->expects(self::once())->method('addErrorMessage')
            ->with(self::stringContains('already expired'));

        $this->controller(null)->execute();
    }

    public function testAnExpiredBearerThatARefreshTokenCanRenewIsRevoked(): void
    {
        $token = $this->token(7, 5, false, 'Claude', true);
        $this->tokens->method('getById')->with(7)->willReturn($token);
        $this->tokens->expects(self::once())->method('revoke')->with(7)->willReturn($token);
        $this->messages->expects(self::once())->method('addSuccessMessage');

        $this->controller(null, true)->execute();
    }

    private function refreshTokens(bool $renewable): RefreshTokenRepository
    {
        $repo = $this->createMock(RefreshTokenRepository::class);
        $repo->method('getRenewableAccessTokenIds')->willReturn($renewable ? [7] : []);

        return $repo;
    }

    /**
     * @param int $id
     * @param int $adminUserId
     * @param bool $revoked
     * @param string $name
     * @return Token
     */
    private function token(int $id, int $adminUserId, bool $revoked, string $name, bool $expired = false): Token
    {
        $token = $this->createMock(Token::class);
        $token->method('getId')->willReturn($id);
        $token->method('getAdminUserId')->willReturn($adminUserId);
        $token->method('isRevoked')->willReturn($revoked);
        $token->method('isExpired')->willReturn($expired);
        $token->method('getName')->willReturn($name);
        return $token;
    }

    /**
     * @param int|null $ownOnlyUserId Null for a user who sees every connection.
     * @return Revoke
     */
    private function controller(?int $ownOnlyUserId, bool $renewable = false): Revoke
    {
        $request = $this->createMock(HttpRequest::class);
        $request->method('getParam')->willReturnCallback(
            static fn (string $name, mixed $default = null): mixed => $name === 'id' ? '7' : $default
        );
        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $resultFactory = $this->createMock(ResultFactory::class);
        $resultFactory->method('create')->willReturn($redirect);
        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultFactory')->willReturn($resultFactory);
        $context->method('getMessageManager')->willReturn($this->messages);
        $guard = $this->createMock(ConnectionOwnerGuard::class);
        $guard->method('ownOnlyUserId')->willReturn($ownOnlyUserId);

        return new Revoke($context, $this->tokens, $guard, new ConnectionStatus($this->refreshTokens($renewable)));
    }
}
