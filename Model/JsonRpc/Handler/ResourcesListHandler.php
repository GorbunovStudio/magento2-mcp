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
use Magebit\Mcp\Model\JsonRpc\HandlerInterface;
use Magebit\Mcp\Model\JsonRpc\Request;
use Magebit\Mcp\Model\JsonRpc\Response;

/**
 * Handles `resources/list`: the current address of each page.
 */
class ResourcesListHandler implements HandlerInterface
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
        return 'resources/list';
    }

    /**
     * @inheritDoc
     */
    public function handle(Request $request, AuthenticatedContext $context): Response
    {
        return Response::success($request->id, ['resources' => $this->pageRegistry->describeAll()]);
    }
}
