<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\JsonRpc\Handler;

use Magebit\Mcp\Api\PromptRegistryInterface;
use Magebit\Mcp\Model\Auth\AuthenticatedContext;
use Magebit\Mcp\Model\Config\ModuleConfig;
use Magebit\Mcp\Model\JsonRpc\HandlerInterface;
use Magebit\Mcp\Model\JsonRpc\Request;
use Magebit\Mcp\Model\JsonRpc\Response;
use Magebit\Mcp\Model\Prompt\PromptToolsCheck;

/**
 * Handles the `prompts/list` JSON-RPC method. Write-requiring prompts are
 * filtered out when either the global allow-writes flag or the token's own
 * `allow_writes` is off, and so are prompts whose tools are not served, so the client menu never offers an option
 * that `prompts/get` would just reject.
 */
class PromptsListHandler implements HandlerInterface
{
    /**
     * @param PromptRegistryInterface $promptRegistry
     * @param ModuleConfig $config
     * @param PromptToolsCheck $toolsCheck
     */
    public function __construct(
        private readonly PromptRegistryInterface $promptRegistry,
        private readonly ModuleConfig $config,
        private readonly PromptToolsCheck $toolsCheck
    ) {
    }

    /**
     * @inheritDoc
     */
    public function method(): string
    {
        return 'prompts/list';
    }

    /**
     * @inheritDoc
     */
    public function handle(Request $request, AuthenticatedContext $context): Response
    {
        $writesAllowed = $this->config->isAllowWrites() && $context->token->getAllowWrites();
        $prompts = [];

        foreach ($this->promptRegistry->all() as $prompt) {
            if (($prompt->getRequiresWrite() && !$writesAllowed) || !$this->toolsCheck->isServed($prompt)) {
                continue;
            }
            $arguments = [];
            foreach ($prompt->getArguments() as $argument) {
                $arguments[] = [
                    'name' => $argument->name,
                    'description' => $argument->description,
                    'required' => $argument->required,
                ];
            }
            $prompts[] = [
                'name' => $prompt->getName(),
                'title' => $prompt->getTitle(),
                'description' => $prompt->getDescription(),
                'arguments' => $arguments,
            ];
        }

        return Response::success($request->id, ['prompts' => $prompts]);
    }
}
