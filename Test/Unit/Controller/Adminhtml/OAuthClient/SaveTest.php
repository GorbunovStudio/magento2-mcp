<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Controller\Adminhtml\OAuthClient;

use InvalidArgumentException;
use Magebit\Mcp\Api\LoggerInterface;
use Magebit\Mcp\Api\ToolRegistryInterface;
use Magebit\Mcp\Controller\Adminhtml\OAuthClient\Save;
use Magebit\Mcp\Model\Adminhtml\FormDataPersistence;
use Magebit\Mcp\Model\OAuth\AuthorizationOptionsValidator;
use Magebit\Mcp\Model\OAuth\Client;
use Magebit\Mcp\Model\OAuth\ClientCredentialIssuer;
use Magebit\Mcp\Model\OAuth\ClientRepository;
use Magebit\Mcp\Model\TokenRepository;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\View\Element\AbstractBlock;
use Magento\Framework\View\Layout;
use Magento\Framework\View\Page\Config as PageConfig;
use Magento\Framework\View\Page\Title;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\TestCase;

class SaveTest extends TestCase
{
    public function testAnEditedClientWithAnInvalidRedirectUriIsNotSaved(): void
    {
        $request = $this->createMock(HttpRequest::class);
        $request->method('getPostValue')->willReturn([
            'name' => 'Client',
            'redirect_uris' => "http://attacker.example/cb",
            'allow_all_tools' => '1',
        ]);
        $request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'id' ? '5' : $default
        );
        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $resultFactory = $this->createMock(ResultFactory::class);
        $resultFactory->method('create')->willReturn($redirect);
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects(self::once())->method('addErrorMessage')
            ->with(self::stringContains('Redirect URIs must be'));
        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultFactory')->willReturn($resultFactory);
        $context->method('getMessageManager')->willReturn($messages);

        $issuer = $this->createMock(ClientCredentialIssuer::class);
        $issuer->method('assertRedirectUrisValid')->willThrowException(
            new InvalidArgumentException('Redirect URIs must be absolute HTTPS URIs.')
        );
        $clients = $this->createMock(ClientRepository::class);
        $clients->method('getById')->willReturn($this->createMock(Client::class));
        $clients->expects(self::never())->method('save');
        $registry = $this->createMock(ToolRegistryInterface::class);
        $registry->method('has')->willReturn(true);

        $controller = new Save(
            $context,
            $issuer,
            $clients,
            $registry,
            $this->createMock(FormDataPersistence::class),
            $this->createMock(AuthorizationOptionsValidator::class),
            $this->createMock(TokenRepository::class),
            $this->createMock(LoggerInterface::class)
        );
        $controller->execute();
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function clientTypeProvider(): array
    {
        return ['public client' => ['public', true], 'client with a secret' => ['secret', false], 'default' => ['', false]];
    }

    /**
     * @param string $clientType
     * @param bool $expectPublic
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('clientTypeProvider')]
    public function testANewClientIsPublicOnlyWhenTheAdminChoseThat(string $clientType, bool $expectPublic): void
    {
        $post = ['name' => 'Claude Code', 'redirect_uris' => 'http://127.0.0.1/callback', 'allow_all_tools' => '1'];
        if ($clientType !== '') {
            $post['client_type'] = $clientType;
        }
        $request = $this->createMock(HttpRequest::class);
        $request->method('getPostValue')->willReturn($post);
        $request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $default
        );

        $block = $this->createMock(AbstractBlock::class);
        $shown = [];
        $block->method('setData')->willReturnCallback(
            function (string $key, mixed $value) use (&$shown, $block): AbstractBlock {
                $shown[$key] = $value;
                return $block;
            }
        );
        $layout = $this->createMock(Layout::class);
        $layout->method('getBlock')->willReturn($block);
        $title = $this->createMock(Title::class);
        $config = $this->createMock(PageConfig::class);
        $config->method('getTitle')->willReturn($title);
        $page = $this->createMock(Page::class);
        $page->method('getConfig')->willReturn($config);
        $page->method('getLayout')->willReturn($layout);
        $redirect = $this->createMock(Redirect::class);
        $resultFactory = $this->createMock(ResultFactory::class);
        $resultFactory->method('create')->willReturnCallback(
            static fn (string $type): Redirect|Page => $type === ResultFactory::TYPE_PAGE ? $page : $redirect
        );
        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultFactory')->willReturn($resultFactory);
        $context->method('getMessageManager')->willReturn($this->createMock(ManagerInterface::class));

        $issuer = $this->createMock(ClientCredentialIssuer::class);
        $issuer->expects(self::once())->method('issue')
            ->with('Claude Code', ['http://127.0.0.1/callback'], ['*'], self::anything(), $expectPublic)
            ->willReturn([
                'client' => $this->createMock(Client::class),
                'client_id' => 'the-client-id',
                'client_secret' => $expectPublic ? '' : 'the-secret',
            ]);

        $controller = new Save(
            $context,
            $issuer,
            $this->createMock(ClientRepository::class),
            $this->createMock(ToolRegistryInterface::class),
            $this->createMock(FormDataPersistence::class),
            $this->createMock(AuthorizationOptionsValidator::class),
            $this->createMock(TokenRepository::class),
            $this->createMock(LoggerInterface::class)
        );
        $controller->execute();

        self::assertSame('the-client-id', $shown['client_id']);
        self::assertSame($expectPublic ? '' : 'the-secret', $shown['client_secret']);
    }
}
