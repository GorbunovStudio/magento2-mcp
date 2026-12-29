<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Api;

/**
 * Optional addition to {@see PromptInterface} for a prompt whose body asks the client to call tools. The prompt is
 * left out of `prompts/list` and refused by `prompts/get` while any of those tools is not registered or is turned
 * off.
 */
interface ToolDependentPromptInterface
{
    /**
     * @return list<string> Canonical names of the tools the prompt body calls.
     */
    public function getRequiredTools(): array;
}
