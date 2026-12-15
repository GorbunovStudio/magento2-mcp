<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\OAuth;

use Magebit\Mcp\Api\Data\OAuth\ClientInterface;
use Magebit\Mcp\Api\ToolInterface;
use Magebit\Mcp\Api\ToolRegistryInterface;
use Magebit\Mcp\Api\UnderlyingAclAwareInterface;
use Magebit\Mcp\Exception\OAuthException;
use Magebit\Mcp\Model\Acl\AclChecker;
use Magebit\Mcp\Model\Tool\DisabledTools;
use Magebit\Mcp\Model\Tool\ToolAvailability;
use Magebit\Mcp\Model\Tool\WriteMode;
use Magento\User\Model\User;

/**
 * Reduces consent-time inputs (client cap ∩ served tools ∩ admin role ∩ the user's choices) into the granted
 * tool list and the protocol scope. Shared by the Adminhtml authorize controller and the consent tree.
 */
class ToolGrantResolver
{
    /**
     * @param ToolRegistryInterface $toolRegistry
     * @param AclChecker $aclChecker
     * @param DisabledTools $disabledTools
     * @param ToolAvailability $toolAvailability
     */
    public function __construct(
        private readonly ToolRegistryInterface $toolRegistry,
        private readonly AclChecker $aclChecker,
        private readonly DisabledTools $disabledTools,
        private readonly ToolAvailability $toolAvailability
    ) {
    }

    /**
     * What the consent page records: the tools and the protocol scope for the authorization code.
     * `all` grants the wildcard when the client allows every tool, else the client's tools the user may be granted;
     * `selected` grants the ticked tools the same way. `mcp:write` follows the changes choice alone.
     *
     * @param array<int, string> $clientAllowedTools
     * @param string $toolChoice `all` or `selected`
     * @param array<int, string> $tickedTools
     * @param bool $allowChanges
     * @param User $admin
     * @return array{tools: array<int, string>, scope: string}|null Null when no tool is granted.
     */
    public function resolveConsent(
        array $clientAllowedTools,
        string $toolChoice,
        array $tickedTools,
        bool $allowChanges,
        User $admin
    ): ?array {
        if ($toolChoice === 'all' && self::isWildcard($clientAllowedTools)) {
            $tools = [ClientInterface::ALLOW_ALL_TOOLS_SENTINEL];
        } else {
            $tools = $this->intersect(
                $clientAllowedTools,
                $toolChoice === 'all' ? $clientAllowedTools : $tickedTools,
                $admin
            );
        }
        if ($tools === []) {
            return null;
        }
        return [
            'tools' => $tools,
            'scope' => $allowChanges ? Scope::READ->value . ' ' . Scope::WRITE->value : Scope::READ->value,
        ];
    }

    /**
     * A tool the server serves: registered, available, and not turned off in the disabled-tools setting.
     *
     * @param ToolInterface $tool
     * @return bool
     */
    public function isServed(ToolInterface $tool): bool
    {
        return !$this->disabledTools->isDisabled($tool->getName()) && $this->toolAvailability->isAvailable($tool);
    }

    /**
     * A served tool the user's role holds the MCP resource for and, where the tool declares one, its underlying
     * Magento resource: the check `tools/list` applies. Argument-dependent resources stay a call-time check.
     *
     * @param ToolInterface $tool
     * @param User $admin
     * @return bool
     */
    public function isGrantable(ToolInterface $tool, User $admin): bool
    {
        if (!$this->isServed($tool) || !$this->aclChecker->isAllowed($admin, $tool->getAclResource())) {
            return false;
        }
        if ($tool instanceof UnderlyingAclAwareInterface) {
            $underlying = $tool->getUnderlyingAclResource();
            return $underlying === null || $this->aclChecker->isAllowed($admin, $underlying);
        }
        return true;
    }

    /**
     * @param array<int, string> $clientAllowedTools
     * @param array<int, string> $tickedTools
     * @param User $admin
     * @return array<int, string>
     */
    public function intersect(array $clientAllowedTools, array $tickedTools, User $admin): array
    {
        if ($clientAllowedTools === [] || $tickedTools === []) {
            return [];
        }

        $tickedIndex = [];
        foreach ($tickedTools as $name) {
            // @phpstan-ignore function.alreadyNarrowedType
            if (is_string($name) && $name !== '') {
                $tickedIndex[$name] = true;
            }
        }
        if ($tickedIndex === []) {
            return [];
        }

        $tools = $this->toolRegistry->all();
        if (self::isWildcard($clientAllowedTools)) {
            $clientAllowedTools = array_keys($tools);
        }
        $granted = [];
        $seen = [];
        foreach ($clientAllowedTools as $toolName) {
            // @phpstan-ignore function.alreadyNarrowedType
            if (!is_string($toolName) || $toolName === '' || isset($seen[$toolName])) {
                continue;
            }
            if (!isset($tickedIndex[$toolName])) {
                continue;
            }
            if (!isset($tools[$toolName])) {
                continue;
            }
            if (!$this->isGrantable($tools[$toolName], $admin)) {
                continue;
            }
            $seen[$toolName] = true;
            $granted[] = $toolName;
        }
        return $granted;
    }

    /**
     * `true` when at least one granted tool is a WRITE tool — drives the per-token
     * `allow_writes` flag and the `mcp:write` scope-string suffix.
     *
     * @param array<int, string> $grantedTools
     * @return bool
     */
    public function hasWriteTool(array $grantedTools): bool
    {
        $tools = $this->toolRegistry->all();
        foreach ($grantedTools as $name) {
            if (isset($tools[$name]) && $tools[$name]->getWriteMode() === WriteMode::WRITE) {
                return true;
            }
        }
        return false;
    }

    /**
     * Render the OAuth-protocol scope summary for the granted tool set
     * (`mcp:read`, `mcp:write`, or both). Empty list → empty string.
     *
     * @param array<int, string> $grantedTools
     * @return string
     */
    public function summarizeScope(array $grantedTools): string
    {
        if ($grantedTools === []) {
            return '';
        }
        $hasRead = false;
        $hasWrite = false;
        $tools = $this->toolRegistry->all();
        foreach ($grantedTools as $name) {
            if (!isset($tools[$name])) {
                continue;
            }
            if ($tools[$name]->getWriteMode() === WriteMode::WRITE) {
                $hasWrite = true;
            } else {
                $hasRead = true;
            }
        }
        $parts = [];
        if ($hasRead) {
            $parts[] = Scope::READ->value;
        }
        if ($hasWrite) {
            $parts[] = Scope::WRITE->value;
        }
        return implode(' ', $parts);
    }

    /**
     * The tool list to issue a token with for an authorization code's grant: null (every tool the admin's role
     * allows) for the wildcard sentinel, the list otherwise. A grant without tools, or without a record, is
     * refused: the issuer would store an empty list as NULL, which means every tool.
     *
     * @param array<int, string>|null $grantedTools
     * @return array<int, string>|null
     * @throws OAuthException
     */
    public static function toolNamesForIssue(?array $grantedTools): ?array
    {
        if ($grantedTools === null || $grantedTools === []) {
            throw new OAuthException('invalid_grant', 'The authorization grants no tools.');
        }
        return self::isWildcard($grantedTools) ? null : array_values($grantedTools);
    }

    /**
     * `true` when the stored cap is the single-element wildcard list — i.e. the
     * admin chose "allow all current + future tools" on the OAuth client form.
     *
     * @param array<int, string> $clientAllowedTools
     * @return bool
     */
    public static function isWildcard(array $clientAllowedTools): bool
    {
        return count($clientAllowedTools) === 1
            && ($clientAllowedTools[array_key_first($clientAllowedTools)] ?? null)
                === ClientInterface::ALLOW_ALL_TOOLS_SENTINEL;
    }
}
