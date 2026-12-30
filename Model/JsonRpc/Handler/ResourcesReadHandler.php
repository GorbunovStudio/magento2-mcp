<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\JsonRpc\Handler;

use Magebit\Mcp\Model\App\PageRegistry;
use Magebit\Mcp\Model\Auth\AuthenticatedContext;
use Magebit\Mcp\Model\JsonRpc\ErrorCode;
use Magebit\Mcp\Model\JsonRpc\HandlerInterface;
use Magebit\Mcp\Model\JsonRpc\Request;
use Magebit\Mcp\Model\JsonRpc\Response;

/**
 * Handles `resources/read`: a page by its current or an earlier address.
 */
class ResourcesReadHandler implements HandlerInterface
{
    /**
     * @param PageRegistry $pageRegistry
     */
    public function __construct(private readonly PageRegistry $pageRegistry)
    {
    }

    /**
     * @inheritDoc
     */
    public function method(): string
    {
        return 'resources/read';
    }

    /**
     * @inheritDoc
     */
    public function handle(Request $request, AuthenticatedContext $context): Response
    {
        $uri = $request->params['uri'] ?? null;
        $page = is_string($uri) ? $this->pageRegistry->read($uri) : null;
        if ($page === null) {
            return Response::failure($request->id, ErrorCode::INVALID_PARAMS, 'Resource not found.');
        }

        return Response::success($request->id, ['contents' => [[
            'uri' => $uri,
            'mimeType' => PageRegistry::MIME_TYPE,
            'text' => $page,
            '_meta' => ['ui' => ['prefersBorder' => false]],
        ]]]);
    }
}
