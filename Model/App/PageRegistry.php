<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\App;

use InvalidArgumentException;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\Module\Dir;

/**
 * The pages that clients show in the chat (MCP Apps), registered in di.xml. Clients keep the tool list, so they ask
 * for earlier addresses after an update: raise `version` when a page changes, and every address from version 1 on
 * returns the current page.
 */
class PageRegistry
{
    public const MIME_TYPE = 'text/html;profile=mcp-app';
    public const CHANGE_PAGE = 'change';

    /**
     * @param Dir $moduleDir
     * @param File $file
     * @param array $pages By page name; `file` is a path in the module's view directory.
     * @phpstan-param array<string, array{title: string, module: string, file: string, version: int|string}> $pages
     */
    public function __construct(
        private readonly Dir $moduleDir,
        private readonly File $file,
        private readonly array $pages = []
    ) {
    }

    /**
     * @param string $name
     * @return string The current address.
     * @throws InvalidArgumentException
     */
    public function getUri(string $name): string
    {
        if (!isset($this->pages[$name])) {
            throw new InvalidArgumentException(sprintf('No MCP page is registered as "%s".', $name));
        }

        return $this->uri($name, (int) $this->pages[$name]['version']);
    }

    /**
     * @return array
     * @phpstan-return list<array{uri: string, name: string, title: string, mimeType: string}>
     */
    public function describeAll(): array
    {
        $resources = [];
        foreach ($this->pages as $name => $page) {
            $resources[] = [
                'uri' => $this->getUri($name),
                'name' => $name,
                'title' => $page['title'],
                'mimeType' => self::MIME_TYPE,
            ];
        }

        return $resources;
    }

    /**
     * @param string $uri A current or earlier address.
     * @return string|null The page, or null for an address that was never offered.
     * @throws FileSystemException
     */
    public function read(string $uri): ?string
    {
        foreach ($this->pages as $name => $page) {
            for ($version = (int) $page['version']; $version > 0; $version--) {
                if ($uri === $this->uri($name, $version)) {
                    return $this->file->fileGetContents(
                        $this->moduleDir->getDir($page['module'], Dir::MODULE_VIEW_DIR) . '/' . $page['file']
                    );
                }
            }
        }

        return null;
    }

    /**
     * @param string $name
     * @param int $version
     * @return string
     */
    private function uri(string $name, int $version): string
    {
        return sprintf('ui://magebit-mcp/%s-v%d.html', $name, $version);
    }
}
