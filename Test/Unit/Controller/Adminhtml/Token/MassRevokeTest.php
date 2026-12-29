<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Controller\Adminhtml\Token;

use Magebit\Mcp\Api\LoggerInterface;
use Magebit\Mcp\Controller\Adminhtml\Token\MassRevoke;
use Magebit\Mcp\Model\Adminhtml\ConnectionOwnerGuard;
use Magebit\Mcp\Model\Adminhtml\ConnectionStatus;
use Magebit\Mcp\Model\ResourceModel\Token\Collection;
use Magebit\Mcp\Model\ResourceModel\Token\CollectionFactory;
use Magebit\Mcp\Model\OAuth\RefreshTokenRepository;
use Magebit\Mcp\Model\Token;
use Magebit\Mcp\Model\TokenRepository;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Ui\Component\MassAction\Filter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The mass revoke counts only the rows it ended, leaves renewed or already revoked rows out and says so once.
 */
class MassRevokeTest extends TestCase
{
    private const SKIPPED_NOTICE = 'Some selected connections were renewed or already revoked';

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

    /**
     * @phpstan-var LoggerInterface&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->messages = $this->createMock(ManagerInterface::class);
        $this->tokens = $this->createMock(TokenRepository::class);
    }

    public function testActiveRowsAreRevokedAndCounted(): void
    {
        $this->tokens->expects(self::exactly(2))->method('revoke');
        $this->messages->expects(self::once())->method('addSuccessMessage')->with(self::stringContains('2'));
        $this->messages->expects(self::never())->method('addNoticeMessage');

        $this->controller([$this->row(1, false), $this->row(2, false)])->execute();
    }

    public function testARevokeThatThrowsIsCountedAsFailedWarnedOnceAndLogged(): void
    {
        $this->tokens->expects(self::exactly(2))->method('revoke')->willReturnCallback(
            function (int $id): Token {
                if ($id === 2) {
                    throw new \RuntimeException('db gone');
                }
                return $this->createMock(Token::class);
            }
        );
        $this->messages->expects(self::once())->method('addSuccessMessage')
            ->with('Revoked 1 connection(s).');
        $this->messages->expects(self::once())->method('addWarningMessage')
            ->with(self::stringContains('1 connection(s) could not be revoked'));
        $this->messages->expects(self::never())->method('addNoticeMessage');
        $this->logger->expects(self::once())->method('error')->with(
            self::anything(),
            ['token_id' => 2, 'error' => 'db gone']
        );

        $this->controller([$this->row(1, false), $this->row(2, false)])->execute();
    }

    public function testARevokedRowIsLeftOutOfTheCountAndReportedOnce(): void
    {
        $this->tokens->expects(self::exactly(2))->method('revoke');
        $this->messages->expects(self::once())->method('addSuccessMessage')->with(self::stringContains('2'));
        $this->messages->expects(self::once())->method('addNoticeMessage')
            ->with(self::stringContains(self::SKIPPED_NOTICE));

        $this->controller([$this->row(1, false), $this->row(2, true), $this->row(3, false)])->execute();
    }

    public function testExpiredRowsWithNothingToRenewThemAreLeftOutAndReportedOnce(): void
    {
        // Row 1 expired with no refresh token; row 2 expired but renewable; row 3 active.
        $this->tokens->expects(self::exactly(2))->method('revoke');
        $this->messages->expects(self::once())->method('addSuccessMessage')->with(self::stringContains('2'));
        $this->messages->expects(self::once())->method('addNoticeMessage')
            ->with(self::stringContains('already expired'));
        $rows = [$this->row(1, false, true), $this->row(2, false, true), $this->row(3, false)];

        $this->controller($rows)->execute();
    }

    public function testOnlyRevokedRowsRevokeNothingAndReportOnce(): void
    {
        $this->tokens->expects(self::never())->method('revoke');
        $this->messages->expects(self::never())->method('addSuccessMessage');
        $notices = [];
        $this->messages->method('addNoticeMessage')->willReturnCallback(
            function (string $notice) use (&$notices): ManagerInterface {
                $notices[] = $notice;
                return $this->messages;
            }
        );

        $this->controller([$this->row(1, true), $this->row(2, true)])->execute();

        self::assertCount(2, $notices);
        self::assertStringContainsString('No connections were revoked', $notices[0]);
        self::assertStringContainsString(self::SKIPPED_NOTICE, $notices[1]);
    }

    public function testAnOwnOnlyUserSelectionIsLimitedToTheirOwnConnections(): void
    {
        $collection = $this->collection([]);
        $collection->expects(self::once())->method('addFieldToFilter')->with('admin_user_id', ['eq' => 5]);
        $this->messages->method('addNoticeMessage');

        $this->controller([], 5, $collection)->execute();
    }

    public function testAnOwnOnlyFilteredSelectAllAddsTheFiltersNoticeOnce(): void
    {
        $this->messages->expects(self::once())->method('addSuccessMessage')->with(self::stringContains('1'));
        $this->messages->expects(self::once())->method('addNoticeMessage')
            ->with(self::stringContains('moved outside your filters'));

        $this->controller([$this->row(1, false)], 5, null, ['excluded' => 'false', 'filters' => ['id' => ['to' => 5]]])
            ->execute();
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('requestsWithoutTheFiltersNotice')]
    public function testOtherRequestsGetNoFiltersNotice(?int $ownOnlyUserId, array $params): void
    {
        $this->messages->expects(self::once())->method('addSuccessMessage');
        $this->messages->expects(self::never())->method('addNoticeMessage');

        $this->controller([$this->row(1, false)], $ownOnlyUserId, null, $params)->execute();
    }

    /**
     * @return array<string, array{0: int|null, 1: array<string, mixed>}>
     */
    public static function requestsWithoutTheFiltersNotice(): array
    {
        return [
            'own-only, unfiltered Select All' => [5, ['excluded' => 'false', 'filters' => ['placeholder' => true]]],
            'own-only, ticked rows' => [5, ['selected' => ['1'], 'filters' => ['id' => ['to' => 5]]]],
            'MCP Connections permission, filtered Select All' => [
                null,
                ['excluded' => 'false', 'filters' => ['id' => ['to' => 5]]],
            ],
        ];
    }

    /**
     * @param int $id
     * @param bool $revoked
     * @return Token
     */
    private function row(int $id, bool $revoked, bool $expired = false): Token
    {
        $token = $this->createMock(Token::class);
        $token->method('getId')->willReturn($id);
        $token->method('isRevoked')->willReturn($revoked);
        $token->method('isExpired')->willReturn($expired);
        return $token;
    }

    /**
     * @param array<int, Token> $rows
     * @return Collection&MockObject
     */
    private function collection(array $rows): Collection&MockObject
    {
        $collection = $this->createMock(Collection::class);
        $collection->method('getItems')->willReturn($rows);
        return $collection;
    }

    /**
     * @param array<int, Token> $rows
     * @param int|null $ownOnlyUserId
     * @param Collection|null $collection
     * @param array<string, mixed> $params
     * @return MassRevoke
     */
    private function controller(
        array $rows,
        ?int $ownOnlyUserId = null,
        ?Collection $collection = null,
        array $params = []
    ): MassRevoke {
        $collection ??= $this->collection($rows);
        $factory = $this->createMock(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);
        $filter = $this->createMock(Filter::class);
        $filter->method('getCollection')->willReturnArgument(0);

        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $resultFactory = $this->createMock(ResultFactory::class);
        $resultFactory->method('create')->willReturn($redirect);
        $context = $this->createMock(Context::class);
        $context->method('getResultFactory')->willReturn($resultFactory);
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(static fn (string $key) => $params[$key] ?? null);
        $context->method('getRequest')->willReturn($request);
        $context->method('getMessageManager')->willReturn($this->messages);
        $guard = $this->createMock(ConnectionOwnerGuard::class);
        $guard->method('ownOnlyUserId')->willReturn($ownOnlyUserId);

        $refreshTokens = $this->createMock(RefreshTokenRepository::class);
        $refreshTokens->method('getRenewableAccessTokenIds')->willReturnCallback(
            static fn (array $ids): array => array_values(array_intersect($ids, [2]))
        );

        return new MassRevoke($context, $filter, $factory, $this->tokens, $guard, new ConnectionStatus($refreshTokens), $this->logger);
    }
}
