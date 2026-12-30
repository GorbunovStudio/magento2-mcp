<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Controller\Adminhtml\Oauth;

use Magebit\Mcp\Api\LoggerInterface;
use Magebit\Mcp\Api\ToolInterface;
use Magebit\Mcp\Api\ToolRegistryInterface;
use Magebit\Mcp\Controller\Adminhtml\Oauth\Authorize;
use Magebit\Mcp\Model\Acl\AclChecker;
use Magebit\Mcp\Model\Auth\AdminUserLookup;
use Magebit\Mcp\Model\Auth\ApprovalMethod;
use Magebit\Mcp\Model\OAuth\AdminAuthorizationDecision;
use Magebit\Mcp\Model\OAuth\AdminAuthorizationGate;
use Magebit\Mcp\Model\OAuth\AuthCodeIssuer;
use Magebit\Mcp\Model\OAuth\AuthMode;
use Magebit\Mcp\Model\OAuth\AuthorizeHandoffStorage;
use Magebit\Mcp\Model\OAuth\Client;
use Magebit\Mcp\Model\OAuth\ClientRepository;
use Magebit\Mcp\Model\OAuth\ConsentParamsResolver;
use Magebit\Mcp\Model\OAuth\FormActionCspWhitelister;
use Magebit\Mcp\Model\OAuth\InlineErrorRenderer;
use Magebit\Mcp\Model\OAuth\RedirectUriValidator;
use Magebit\Mcp\Model\OAuth\ScopeValidator;
use Magebit\Mcp\Model\OAuth\ToolGrantResolver;
use Magebit\Mcp\Model\Tool\DisabledTools;
use Magebit\Mcp\Model\Tool\ToolAvailability;
use Magebit\Mcp\Model\Tool\WriteMode;
use Magebit\Mcp\Model\Url\PublicUrlBuilder;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\View\Result\PageFactory;
use Magento\User\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * What the consent decision records and how it answers the client: the tool choice, the changes choice, the empty
 * selection, and `iss` on every redirect back.
 */
class AuthorizeTest extends TestCase
{
    private const REDIRECT_URI = 'http://127.0.0.1:49152/callback';
    private const ISSUER = 'https://example.com/mcp';

    /**
     * @phpstan-var AuthCodeIssuer&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private AuthCodeIssuer&MockObject $codeIssuer;

    private string $location = '';

    protected function setUp(): void
    {
        $this->codeIssuer = $this->createMock(AuthCodeIssuer::class);
        $this->location = '';
    }

    /**
     * @return array<string, array{array<string, mixed>, array<int, string>, array<int, string>, string}>
     */
    public static function approvalProvider(): array
    {
        $post = static fn (array $extra): array => $extra;

        return [
            'all tools, changes allowed' => [
                $post(['tool_choice' => 'all', 'allow_changes' => '1']),
                ['*'],
                ['*'],
                'mcp:read mcp:write',
            ],
            'all tools ignores ticks' => [
                $post(['tool_choice' => 'all', 'allow_changes' => '1', 'resource' => ['Mod::whoami']]),
                ['*'],
                ['*'],
                'mcp:read mcp:write',
            ],
            'all tools, read only' => [
                $post(['tool_choice' => 'all']),
                ['*'],
                ['*'],
                'mcp:read',
            ],
            'selection of a read tool, changes allowed' => [
                $post(['tool_choice' => 'selected', 'allow_changes' => '1', 'resource' => ['Mod::whoami']]),
                ['*'],
                ['system.whoami'],
                'mcp:read mcp:write',
            ],
            'selection with a write tool, read only' => [
                $post(['tool_choice' => 'selected', 'resource' => ['Mod::whoami', 'Mod::flush']]),
                ['*'],
                ['system.whoami', 'system.cache.flush'],
                'mcp:read',
            ],
            'all tools of a client limited to a list' => [
                $post(['tool_choice' => 'all', 'allow_changes' => '1']),
                ['system.whoami', 'system.cache.flush'],
                ['system.whoami', 'system.cache.flush'],
                'mcp:read mcp:write',
            ],
            'ticked tool outside the client list is dropped' => [
                $post(['tool_choice' => 'selected', 'resource' => ['Mod::whoami', 'Mod::flush']]),
                ['system.whoami'],
                ['system.whoami'],
                'mcp:read',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @param array<int, string> $clientTools
     * @param array<int, string> $expectedTools
     * @param string $expectedScope
     * @return void
     */
    #[DataProvider('approvalProvider')]
    public function testApprovalRecordsTheToolsAndTheChangesChoice(
        array $post,
        array $clientTools,
        array $expectedTools,
        string $expectedScope
    ): void {
        $this->codeIssuer->expects(self::once())->method('issue')->with(
            9,
            42,
            self::REDIRECT_URI,
            'challenge',
            'S256',
            $expectedScope,
            $expectedTools
        )->willReturn('the-code');

        $this->submit($post + ['oauth_action' => 'approve'], $clientTools);

        $query = $this->query();
        self::assertSame('the-code', $query['code']);
        self::assertSame('xyz', $query['state']);
        self::assertSame(self::ISSUER, $query['iss']);
    }

    /**
     * @return array<string, array{array<string, mixed>, ApprovalMethod}>
     */
    public static function approvalMethodProvider(): array
    {
        return [
            'not chosen' => [[], ApprovalMethod::PAGE],
            'page' => [['approval_method' => 'page'], ApprovalMethod::PAGE],
            'chat' => [['approval_method' => 'chat'], ApprovalMethod::CHAT],
            'unknown value' => [['approval_method' => 'x'], ApprovalMethod::PAGE],
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @param ApprovalMethod $expected
     * @return void
     */
    #[DataProvider('approvalMethodProvider')]
    public function testTheCodeCarriesTheApprovalMethodAndNotInItsScope(array $post, ApprovalMethod $expected): void
    {
        $this->codeIssuer->expects(self::once())->method('issue')->with(
            9,
            42,
            self::REDIRECT_URI,
            'challenge',
            'S256',
            'mcp:read mcp:write',
            ['*'],
            $expected
        )->willReturn('the-code');

        $this->submit(
            $post + ['oauth_action' => 'approve', 'tool_choice' => 'all', 'allow_changes' => '1'],
            ['*'],
            // The query never decides.
            ['approval_method' => 'chat']
        );
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function nothingGrantedProvider(): array
    {
        return [
            'selection with no tick' => [['tool_choice' => 'selected', 'allow_changes' => '1']],
            'selection of an unknown tool' => [['tool_choice' => 'selected', 'resource' => ['Mod::unknown']]],
            'no tool choice posted' => [['allow_changes' => '1']],
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @return void
     */
    #[DataProvider('nothingGrantedProvider')]
    public function testNothingGrantedRedirectsWithAccessDenied(array $post): void
    {
        $this->codeIssuer->expects(self::never())->method('issue');

        $this->submit($post + ['oauth_action' => 'approve'], ['*']);

        $query = $this->query();
        self::assertSame('access_denied', $query['error']);
        self::assertSame('xyz', $query['state']);
        self::assertSame(self::ISSUER, $query['iss']);
    }

    public function testUrlParametersCannotOverrideTheSubmittedDecision(): void
    {
        $this->codeIssuer->expects(self::never())->method('issue');

        $this->submit(['oauth_action' => 'deny'], ['*'], ['oauth_action' => 'approve', 'tool_choice' => 'all']);

        self::assertSame('access_denied', $this->query()['error']);
    }

    public function testUrlParametersCannotWidenTheSubmittedGrant(): void
    {
        $this->codeIssuer->expects(self::once())->method('issue')->with(
            9,
            42,
            self::REDIRECT_URI,
            'challenge',
            'S256',
            'mcp:read',
            ['system.whoami']
        )->willReturn('the-code');

        $this->submit(
            ['oauth_action' => 'approve', 'tool_choice' => 'selected', 'resource' => ['Mod::whoami']],
            ['*'],
            ['tool_choice' => 'all', 'allow_changes' => '1']
        );
    }

    public function testAMissingActionIsADenial(): void
    {
        $this->codeIssuer->expects(self::never())->method('issue');

        $this->submit(['tool_choice' => 'all', 'allow_changes' => '1'], ['*']);

        self::assertSame('access_denied', $this->query()['error']);
    }

    public function testDenialRedirectsWithAccessDeniedStateAndIssuer(): void
    {
        $this->codeIssuer->expects(self::never())->method('issue');

        $this->submit(['oauth_action' => 'deny'], ['*']);

        $query = $this->query();
        self::assertSame('access_denied', $query['error']);
        self::assertSame('xyz', $query['state']);
        self::assertSame(self::ISSUER, $query['iss']);
    }

    /**
     * @return array<string, string>
     */
    private function query(): array
    {
        self::assertStringStartsWith(self::REDIRECT_URI . '?', $this->location);
        parse_str((string) parse_url($this->location, PHP_URL_QUERY), $query);
        /** @var array<string, string> $query */
        return $query;
    }

    /**
     * @param array<string, mixed> $post
     * @param array<int, string> $clientTools
     * @param array<string, mixed> $query Parameters of the consent URL, which Magento's getParam() prefers.
     * @return void
     */
    private function submit(array $post, array $clientTools, array $query = []): void
    {
        $request = $this->createMock(HttpRequest::class);
        $request->method('isPost')->willReturn(true);
        // getParam() reads the query before the body, as Magento does; the decision must come from the body.
        $request->method('getParam')->willReturnCallback(
            static fn (string $name, mixed $default = null): mixed => $name === 'h'
                ? 'nonce'
                : ($query[$name] ?? $post[$name] ?? $default)
        );
        $request->method('getPost')->willReturnCallback(
            static fn (string $name, mixed $default = null): mixed => $post[$name] ?? $default
        );

        $response = $this->createMock(HttpResponse::class);
        $response->method('setHeader')->willReturnCallback(
            function (string $name, string $value) use ($response): HttpResponse {
                if ($name === 'Location') {
                    $this->location = $value;
                }
                return $response;
            }
        );

        $admin = $this->createMock(User::class);
        $admin->method('getId')->willReturn(42);
        $auth = $this->createMock(Auth::class);
        $auth->method('getUser')->willReturn($admin);

        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResponse')->willReturn($response);
        $context->method('getAuth')->willReturn($auth);

        $client = $this->createMock(Client::class);
        $client->method('getId')->willReturn(9);
        $client->method('getClientId')->willReturn('client-id');
        $client->method('getAllowedTools')->willReturn($clientTools);
        $client->method('getAuthMode')->willReturn(AuthMode::PERSONAL);
        $clients = $this->createMock(ClientRepository::class);
        $clients->method('getByClientId')->willReturn($client);

        $handoff = $this->createMock(AuthorizeHandoffStorage::class);
        $handoff->method('consume')->with('nonce')->willReturn([
            'client_id' => 'client-id',
            'redirect_uri' => self::REDIRECT_URI,
            'state' => 'xyz',
            'code_challenge' => 'challenge',
            'code_challenge_method' => 'S256',
        ]);

        $redirectValidator = $this->createMock(RedirectUriValidator::class);
        $redirectValidator->method('isAllowed')->willReturn(true);
        $gate = $this->createMock(AdminAuthorizationGate::class);
        $gate->method('decide')->willReturn(AdminAuthorizationDecision::ALLOW);
        $urlBuilder = $this->createMock(PublicUrlBuilder::class);
        $urlBuilder->method('getIssuerUrl')->willReturn(self::ISSUER);

        $registry = $this->registry();
        $acl = $this->createMock(AclChecker::class);
        $acl->method('isAllowed')->willReturn(true);
        $availability = $this->createMock(ToolAvailability::class);
        $availability->method('isAvailable')->willReturn(true);
        $grants = new ToolGrantResolver(
            $registry,
            $acl,
            $this->createMock(DisabledTools::class),
            $availability
        );

        $controller = new Authorize(
            $context,
            $this->createMock(PageFactory::class),
            $handoff,
            $redirectValidator,
            $this->codeIssuer,
            new ScopeValidator(),
            $grants,
            new ConsentParamsResolver($clients, $registry, $grants, $this->createMock(AdminUserLookup::class)),
            $this->createMock(InlineErrorRenderer::class),
            $gate,
            $this->createMock(FormActionCspWhitelister::class),
            $urlBuilder,
            $this->createMock(LoggerInterface::class)
        );
        $controller->execute();
    }

    /**
     * @return ToolRegistryInterface
     */
    private function registry(): ToolRegistryInterface
    {
        $tools = [];
        foreach (['system.whoami' => ['Mod::whoami', WriteMode::READ], 'system.cache.flush' => ['Mod::flush', WriteMode::WRITE]] as $name => [$resource, $mode]) {
            $tool = $this->createMock(ToolInterface::class);
            $tool->method('getName')->willReturn($name);
            $tool->method('getAclResource')->willReturn($resource);
            $tool->method('getWriteMode')->willReturn($mode);
            $tools[$name] = $tool;
        }
        $registry = $this->createMock(ToolRegistryInterface::class);
        $registry->method('all')->willReturn($tools);
        return $registry;
    }
}
