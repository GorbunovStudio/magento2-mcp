<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Prompt;

use Magebit\Mcp\Api\PromptInterface;
use Magebit\Mcp\Api\ToolDependentPromptInterface;
use Magebit\Mcp\Api\ToolRegistryInterface;
use Magebit\Mcp\Model\Tool\DisabledTools;

/**
 * Tells whether every tool a prompt asks the client to call is served. Permissions are not checked here; they are
 * refusals of the tool calls themselves.
 */
class PromptToolsCheck
{
    /**
     * @param ToolRegistryInterface $toolRegistry
     * @param DisabledTools $disabledTools
     */
    public function __construct(
        private readonly ToolRegistryInterface $toolRegistry,
        private readonly DisabledTools $disabledTools
    ) {
    }

    /**
     * @param PromptInterface $prompt
     * @return bool
     */
    public function isServed(PromptInterface $prompt): bool
    {
        if (!$prompt instanceof ToolDependentPromptInterface) {
            return true;
        }
        foreach ($prompt->getRequiredTools() as $tool) {
            if (!$this->toolRegistry->has($tool) || $this->disabledTools->isDisabled($tool)) {
                return false;
            }
        }
        return true;
    }
}
