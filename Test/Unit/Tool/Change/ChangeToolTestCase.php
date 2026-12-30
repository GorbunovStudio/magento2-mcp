<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Tool\Change;

use Magebit\Mcp\Api\ChangeHandlerInterface;
use Magebit\Mcp\Api\Data\ChangePreview;
use Magebit\Mcp\Api\Data\TokenInterface;
use Magebit\Mcp\Api\LoggerInterface;
use Magebit\Mcp\Model\Acl\AclChecker;
use Magebit\Mcp\Model\Auth\ApprovalMethod;
use Magebit\Mcp\Model\Auth\AuthenticatedContext;
use Magebit\Mcp\Model\Auth\AuthenticatedContextProvider;
use Magebit\Mcp\Model\Change\ChangeApplier;
use Magebit\Mcp\Model\Change\ChangeFlow;
use Magebit\Mcp\Model\Change\ChangeHandlerPool;
use Magebit\Mcp\Model\Change\ChangePlanner;
use Magebit\Mcp\Model\Change\ChangeRowReader;
use Magebit\Mcp\Model\Change\ConnectionColumns;
use Magebit\Mcp\Model\Change\PreviewRenderer;
use Magebit\Mcp\Model\Config\ModuleConfig;
use Magebit\Mcp\Model\OAuth\ClientRepository;
use Magebit\Mcp\Model\Tool\DisabledTools;
use Magebit\Mcp\Model\ResourceModel\Change as ChangeResource;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\User\Model\User;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Shared fixtures of the change tool tests: the connection of the call, the stored rows and the clock.
 */
abstract class ChangeToolTestCase extends TestCase
{
    protected const NOW = '2026-12-16 10:00:00';

    protected AuthenticatedContextProvider $contextProvider;
    protected MockObject&TokenInterface $token;
    protected MockObject&ChangeResource $resource;
    protected MockObject&Mysql $db;
    protected MockObject&ChangeHandlerInterface $handler;
    protected MockObject&DateTime $dateTime;
    protected MockObject&DisabledTools $disabledTools;
    protected MockObject&LockManagerInterface $lockManager;
    protected MockObject&LoggerInterface $logger;
    protected ChangeHandlerPool $pool;
    protected ApprovalMethod $method = ApprovalMethod::PAGE;
    /** @var list<string>|null */
    protected ?array $scopes = null;
    /** @var list<string> */
    protected array $deniedResources = [];
    protected int $transactionLevel = 0;
    protected ?RuntimeException $rollbackFailure = null;
    protected ChangeRowReader $rowReader;

    /** @var array<int, array<string, mixed>> */
    protected array $rows = [];

    protected function setUp(): void
    {
        $this->token = $this->createMock(TokenInterface::class);
        $this->token->method('getId')->willReturn(7);
        $this->token->method('getOAuthClientId')->willReturn(3);
        $this->token->method('getName')->willReturn('Script');
        $this->token->method('getScopes')->willReturnCallback(fn (): ?array => $this->scopes);
        $this->token->method('getApprovalMethod')->willReturnCallback(fn (): ApprovalMethod => $this->method);
        $this->token->method('getAllowWrites')->willReturn(true);
        $user = $this->getMockBuilder(User::class)->disableOriginalConstructor()->getMock();
        $user->method('getId')->willReturn(5);
        $user->method('getUsername')->willReturn('jdoe');
        $this->contextProvider = new AuthenticatedContextProvider();
        $this->contextProvider->set(new AuthenticatedContext($this->token, $user));

        $this->disabledTools = $this->createMock(DisabledTools::class);
        $this->db = $this->createMock(Mysql::class);
        $this->db->method('getTransactionLevel')->willReturnCallback(fn (): int => $this->transactionLevel);
        $this->db->method('beginTransaction')->willReturnCallback(function (): Mysql {
            $this->transactionLevel++;
            return $this->db;
        });
        $this->db->method('rollBack')->willReturnCallback(function (): Mysql {
            if ($this->rollbackFailure !== null) {
                throw $this->rollbackFailure;
            }
            $this->transactionLevel--;
            return $this->db;
        });
        $this->resource = $this->createMock(ChangeResource::class);
        $this->resource->method('connection')->willReturn($this->db);
        $this->resource->method('fetch')->willReturnCallback(
            fn (int $id): ?array => $this->rows[$id] ?? null
        );
        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturn(true);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->handler = $this->createMock(ChangeHandlerInterface::class);
        $this->pool = new ChangeHandlerPool(['order_email' => $this->handler]);
        $this->rowReader = new ChangeRowReader($this->resource);
        $this->dateTime = $this->createMock(DateTime::class);
        $this->dateTime->method('gmtTimestamp')->willReturn(strtotime(self::NOW . ' UTC'));
        $this->dateTime->method('gmtDate')->willReturnCallback(
            static fn (?string $format = null, mixed $input = null): string
                => $input === null ? self::NOW : gmdate($format ?? 'Y-m-d H:i:s', is_numeric($input) ? (int) $input : 0)
        );
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    protected function row(array $overrides = []): array
    {
        return $overrides + [
            'change_id' => 10,
            'admin_user_id' => 5,
            'admin_username' => 'jdoe',
            'oauth_client_id' => 3,
            'client_name' => 'Claude',
            'token_id' => 7,
            'tool' => 'order.update_email',
            'entity_type' => 'order_email',
            'entity_id' => 42,
            'approval_method' => $this->method->value,
            'arguments_json' => '{"email":"new@example.com","order_number":"1"}',
            'payload_json' => '{"email":"new@example.com"}',
            'diff_json' => '[{"record":"Order 1","field":"email","old":"a@example.com","new":"new@example.com"}]',
            'before_json' => '{"email":"a@example.com"}',
            'after_json' => null,
            'acl_resources_json' => '["Magento_Sales::actions_view"]',
            'revert_refusal' => null,
            'reverts_change_id' => null,
            'expires_at' => '2026-12-16 10:15:00',
            'applied_at' => null,
            'cancelled_at' => null,
        ];
    }

    protected function applier(): ChangeApplier
    {
        return new ChangeApplier(
            $this->pool,
            $this->resource,
            $this->rowReader,
            $this->lockManager,
            $this->dateTime,
            $this->disabledTools,
            $this->aclChecker(),
            $this->logger
        );
    }

    protected function aclChecker(): AclChecker
    {
        $aclChecker = $this->createMock(AclChecker::class);
        $aclChecker->method('isAllowed')->willReturnCallback(
            fn (User $user, string $resource): bool => !in_array($resource, $this->deniedResources, true)
        );

        return $aclChecker;
    }

    protected function flow(): ChangeFlow
    {
        $moduleConfig = $this->createMock(ModuleConfig::class);
        $moduleConfig->method('getChangeLifetimeSeconds')->willReturn(900);

        return new ChangeFlow(
            $this->contextProvider,
            new ChangePlanner(
                $this->pool,
                $this->resource,
                $this->rowReader,
                new ConnectionColumns($this->contextProvider, $this->createMock(ClientRepository::class)),
                $this->dateTime,
                $moduleConfig
            ),
            $this->applier(),
            $this->resource,
            $this->rowReader,
            new PreviewRenderer()
        );
    }

    /**
     * Collects the row that `insertRow()` gets.
     *
     * @param array<string, mixed> $stored
     */
    protected function collectInsertedRow(array &$stored, int $changeId): void
    {
        $this->resource->method('insertRow')->willReturnCallback(
            static function (array $row) use (&$stored, $changeId): int {
                $stored = $row;
                return $changeId;
            }
        );
    }

    protected function preview(): ChangePreview
    {
        return new ChangePreview(
            'Change the email of order #1?',
            'Anna Smith',
            'Change email',
            [['label' => 'Order email', 'old' => 'a@example.com', 'new' => 'new@example.com']],
            'What else changes',
            [['text' => '1 other order', 'records' => ['2']]],
            'Nobody gets an email. You can undo this change.',
            ['order' => ['order_number' => '1']],
            ['changes' => [
                ['record' => 'order', 'order_numbers' => ['1'], 'field' => 'email', 'old' => 'a@example.com', 'new' => 'new@example.com'],
            ]],
            []
        );
    }
}
