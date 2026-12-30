<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\JsonRpc\Handler;

use Magebit\Mcp\Api\Data\TokenInterface;
use Magebit\Mcp\Model\App\PageRegistry;
use Magebit\Mcp\Model\Auth\AuthenticatedContext;
use Magebit\Mcp\Model\JsonRpc\ErrorCode;
use Magebit\Mcp\Model\JsonRpc\Handler\ResourcesListHandler;
use Magebit\Mcp\Model\JsonRpc\Handler\ResourcesReadHandler;
use Magebit\Mcp\Model\JsonRpc\Request;
use Magebit\Mcp\Model\JsonRpc\Response;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\Module\Dir;
use Magento\User\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ResourcesHandlersTest extends TestCase
{
    private PageRegistry $registry;

    protected function setUp(): void
    {
        $dir = $this->createMock(Dir::class);
        $dir->method('getDir')->with('Magebit_Mcp', 'view')->willReturn('/module/view');
        $file = $this->createMock(File::class);
        $file->method('fileGetContents')->with('/module/view/base/web/mcp/change.html')->willReturn('<html>');
        $this->registry = new PageRegistry($dir, $file, ['change' => [
            'title' => 'Confirm a change',
            'module' => 'Magebit_Mcp',
            'file' => 'base/web/mcp/change.html',
            'version' => 2,
        ]]);
    }

    private function context(): AuthenticatedContext
    {
        return new AuthenticatedContext($this->createMock(TokenInterface::class), $this->createMock(User::class));
    }

    private function read(mixed $uri): Response
    {
        return (new ResourcesReadHandler($this->registry))
            ->handle(new Request(1, false, 'resources/read', ['uri' => $uri]), $this->context());
    }

    public function testListsOnlyTheCurrentAddress(): void
    {
        $response = (new ResourcesListHandler($this->registry))
            ->handle(new Request(1, false, 'resources/list', []), $this->context());

        self::assertSame(['resources' => [[
            'uri' => 'ui://magebit-mcp/change-v2.html',
            'name' => 'change',
            'title' => 'Confirm a change',
            'mimeType' => 'text/html;profile=mcp-app',
        ]]], $response->result);
    }

    #[DataProvider('knownAddresses')]
    public function testReadsTheCurrentPageAtEveryAddress(string $uri): void
    {
        $contents = $this->read($uri)->result['contents'] ?? null;

        self::assertIsArray($contents);
        self::assertIsArray($contents[0]);
        self::assertSame($uri, $contents[0]['uri']);
        self::assertSame('text/html;profile=mcp-app', $contents[0]['mimeType']);
        self::assertSame('<html>', $contents[0]['text']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function knownAddresses(): array
    {
        return ['current' => ['ui://magebit-mcp/change-v2.html'], 'earlier' => ['ui://magebit-mcp/change-v1.html']];
    }

    #[DataProvider('unknownAddresses')]
    public function testAnUnknownAddressIsNotFound(mixed $uri): void
    {
        $error = $this->read($uri)->error;

        self::assertNotNull($error);
        self::assertSame(ErrorCode::INVALID_PARAMS, $error->code);
        self::assertSame('Resource not found.', $error->message);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unknownAddresses(): array
    {
        return [
            'later version' => ['ui://magebit-mcp/change-v3.html'],
            'another page' => ['ui://magebit-mcp/other-v1.html'],
            'no address' => [null],
        ];
    }
}
