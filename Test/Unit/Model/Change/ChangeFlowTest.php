<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\Change;

use Magebit\Mcp\Api\RateLimiterInterface;
use Magebit\Mcp\Api\ToolRegistryInterface;
use Magebit\Mcp\Model\AuditLog\AuditContext;
use Magebit\Mcp\Model\Auth\ApprovalMethod;
use Magebit\Mcp\Model\Config\ModuleConfig;
use Magebit\Mcp\Model\JsonRpc\Handler\ToolsCallHandler;
use Magebit\Mcp\Model\JsonRpc\Request;
use Magebit\Mcp\Model\JsonRpc\Response;
use Magebit\Mcp\Model\Tool\SchemaSanitizer;
use Magebit\Mcp\Model\Validator\ArgumentCoercer;
use Magebit\Mcp\Model\Validator\JsonSchemaValidator;
use Magebit\Mcp\Test\Unit\Tool\Change\ChangeToolFixture;
use Magebit\Mcp\Test\Unit\Tool\Change\ChangeToolTestCase;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\Phrase;
use Magento\Framework\Validation\ValidationException;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Change tools called through `tools/call`, by both approval methods.
 */
class ChangeFlowTest extends ChangeToolTestCase
{
    private const ARGUMENTS = ['order_number' => '1', 'email' => 'new@example.com'];

    private ChangeToolFixture $tool;
    private AuditContext $auditContext;

    protected function setUp(): void
    {
        parent::setUp();
        $this->handler->method('getAclResources')->willReturn(['Magento_Sales::actions_view']);
        $this->handler->method('getPreview')->willReturn($this->preview());
        $this->handler->method('getLockNames')->willReturn([]);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function call(array $arguments): Response
    {
        $this->tool = new ChangeToolFixture($this->flow());
        $this->auditContext = new AuditContext();
        $registry = $this->createMock(ToolRegistryInterface::class);
        $registry->method('getCanonicalName')->willReturn($this->tool->getName());
        $registry->method('get')->willReturn($this->tool);
        $config = $this->createMock(ModuleConfig::class);
        $config->method('isAllowWrites')->willReturn(true);
        $handler = new ToolsCallHandler(
            $registry,
            $this->aclChecker(),
            new JsonSchemaValidator(new Validator()),
            $this->createMock(RateLimiterInterface::class),
            $this->createMock(EventManager::class),
            $config,
            $this->auditContext,
            $this->contextProvider,
            $this->logger,
            new ArgumentCoercer(),
            new SchemaSanitizer($this->logger),
            $this->disabledTools
        );

        return $handler->handle(
            new Request(1, false, 'tools/call', ['name' => 'order_update_email', 'arguments' => $arguments]),
            $this->contextProvider->get()
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function resultOf(Response $response): array
    {
        self::assertNull($response->error, $response->error->message ?? '');
        self::assertNotNull($response->result);

        return $response->result;
    }

    private function assertRefused(string $message, Response $response): void
    {
        self::assertNotNull($response->error);
        self::assertStringContainsString($message, $response->error->message);
    }

    public function testThePageGetsThePreviewAndTheCodeOnlyInMeta(): void
    {
        $this->handler->method('snapshot')->willReturn(['email' => 'a@example.com']);
        $this->handler->method('diff')->willReturn([['record' => 'Order 1', 'field' => 'email', 'old' => 'a', 'new' => 'b']]);
        $stored = [];
        $this->collectInsertedRow($stored, 10);

        $result = $this->resultOf($this->call(self::ARGUMENTS));

        self::assertSame([], $result['content']);
        $meta = $result['_meta'];
        self::assertIsArray($meta);
        $page = $meta['magebit-mcp/change'];
        self::assertIsArray($page);
        self::assertSame('Change the email of order #1?', $page['title']);
        $code = $page['approval_code'];
        self::assertIsString($code);
        self::assertSame(43, strlen($code));
        self::assertSame(hash('sha256', $code), $stored['approval_code_hash']);
        $data = $result['structuredContent'];
        self::assertIsArray($data);
        self::assertSame('waiting_for_user', $data['status']);
        self::assertSame(10, $data['change_id']);
        self::assertSame('2026-12-16T10:15:00Z', $data['expires_at']);
        self::assertSame('order_update_email', $data['action']);
        self::assertSame(['order_number' => '1'], $data['order']);
        self::assertTrue($data['can_undo']);
        self::assertArrayNotHasKey('preview_text', $data);
        self::assertStringNotContainsString($code, (string) json_encode([$data, $stored]));
        self::assertSame(
            ['change_id' => 10, 'entity_type' => 'order_email', 'entity_id' => 42],
            $this->auditContext->resultSummary
        );
        self::assertSame('page', $stored['approval_method']);
        self::assertSame(self::ARGUMENTS, json_decode($this->rowReader->string($stored, 'arguments_json'), true));
        self::assertSame(
            '["Mod::order_update_email","Magento_Sales::actions_view"]',
            $stored['acl_resources_json']
        );
    }

    public function testTheChatGetsThePreviewTextInBothFormsAndNoCode(): void
    {
        $this->method = ApprovalMethod::CHAT;
        $this->handler->method('snapshot')->willReturn(['email' => 'a@example.com']);
        $this->handler->method('getRevertRefusal')->willReturn('No way back.');
        $stored = [];
        $this->collectInsertedRow($stored, 10);

        $result = $this->resultOf($this->call(self::ARGUMENTS));

        self::assertArrayNotHasKey('_meta', $result);
        $data = $result['structuredContent'];
        self::assertIsArray($data);
        self::assertSame('needs_approval_in_chat', $data['status']);
        self::assertFalse($data['can_undo']);
        self::assertIsString($data['preview_text']);
        self::assertStringContainsString('Change the email of order', $data['preview_text']);
        self::assertIsString($data['instructions']);
        self::assertStringContainsString('call order_update_email again', $data['instructions']);
        self::assertStringContainsString('approved_change_id: 10', $data['instructions']);
        $content = $result['content'];
        self::assertIsArray($content);
        self::assertCount(1, $content);
        self::assertIsArray($content[0]);
        self::assertIsString($content[0]['text']);
        self::assertSame($data, json_decode($content[0]['text'], true));
        self::assertNull($stored['approval_code_hash']);
        self::assertSame('chat', $stored['approval_method']);
    }

    /**
     * @return array<string, array{0: ApprovalMethod}>
     */
    public static function methods(): array
    {
        return ['page' => [ApprovalMethod::PAGE], 'chat' => [ApprovalMethod::CHAT]];
    }

    #[DataProvider('methods')]
    public function testAnInvalidChangeGivesTheReasonsAndSavesNothing(ApprovalMethod $method): void
    {
        $this->method = $method;
        $this->resource->expects(self::never())->method('insertRow');

        $result = $this->resultOf($this->call(['order_number' => '1', 'email' => 'bad']));

        self::assertSame(['status' => 'invalid', 'errors' => ['Enter a valid email.']], $result['structuredContent']);
        self::assertArrayNotHasKey('_meta', $result);
        self::assertIsArray($result['content']);
        self::assertCount($method === ApprovalMethod::CHAT ? 1 : 0, $result['content']);
    }

    public function testAStateTheHandlerRefusesSavesNothing(): void
    {
        $this->handler->method('snapshot')->willReturn([]);
        $this->handler->method('diff')->willThrowException(new ValidationException(new Phrase('The email is taken.')));
        $this->resource->expects(self::never())->method('insertRow');

        self::assertSame(
            ['status' => 'invalid', 'errors' => ['The email is taken.']],
            $this->resultOf($this->call(self::ARGUMENTS))['structuredContent']
        );
    }

    public function testTheChatApprovalAppliesTheSavedChange(): void
    {
        $this->method = ApprovalMethod::CHAT;
        $this->rows[10] = $this->row();
        $this->handler->method('snapshot')->willReturn(['email' => 'a@example.com']);
        $this->handler->expects(self::once())->method('apply');

        // Clients send numbers as strings at times; the call is coerced before it is compared.
        $result = $this->resultOf($this->call(['email' => 'new@example.com', 'order_number' => '1', 'approved_change_id' => '10']));

        $data = ['status' => 'applied', 'change_id' => 10, 'can_undo' => true];
        self::assertSame($data, $result['structuredContent']);
        self::assertSame([['type' => 'text', 'text' => json_encode($data)]], $result['content']);
        self::assertSame(0, $this->tool->prepared);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: string}>
     */
    public static function otherChanges(): array
    {
        return [
            'other arguments' => [['email' => 'x@example.com'], [], 'another change'],
            'another tool' => [[], ['tool' => 'customer.update_email'], 'another change'],
            'saved for the page' => [[], ['approval_method' => 'page'], 'another approval method'],
            'another user' => [[], ['admin_user_id' => 6], 'another Admin user'],
            'another client' => [[], ['oauth_client_id' => 4], 'another connection'],
            'already applied' => [[], ['applied_at' => self::NOW], 'was applied'],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('otherChanges')]
    public function testTheChatApprovalRefusesAnythingButThePreviewedChange(
        array $arguments,
        array $overrides,
        string $message
    ): void {
        $this->method = ApprovalMethod::CHAT;
        $this->rows[10] = $this->row($overrides);
        $this->handler->expects(self::never())->method('apply');

        $this->assertRefused($message, $this->call($arguments + self::ARGUMENTS + ['approved_change_id' => 10]));
    }

    public function testAPageConnectionRefusesTheApprovalArgument(): void
    {
        $this->rows[10] = $this->row();
        $this->handler->expects(self::never())->method('apply');

        $this->assertRefused('on the page', $this->call(self::ARGUMENTS + ['approved_change_id' => 10]));
    }

    public function testNeedsTheSharedPermission(): void
    {
        $this->deniedResources = ['Magebit_Mcp::tool_change_apply'];
        $this->resource->expects(self::never())->method('insertRow');

        self::assertNotNull($this->call(self::ARGUMENTS)->error);
    }
}
