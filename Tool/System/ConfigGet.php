<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Tool\System;

use Magebit\Mcp\Api\ContextualAclAwareInterface;
use Magebit\Mcp\Api\ToolInterface;
use Magebit\Mcp\Api\ToolResultInterface;
use Magebit\Mcp\Api\UnderlyingAclAwareInterface;
use Magebit\Mcp\Model\Config\ConfigReader;
use Magebit\Mcp\Model\Tool\Result\LongText;
use Magebit\Mcp\Model\Tool\Schema\Builder\IntegerBuilder;
use Magebit\Mcp\Model\Tool\Schema\Builder\StringBuilder;
use Magebit\Mcp\Model\Tool\Schema\Schema;
use Magebit\Mcp\Model\Tool\ToolResult;
use Magebit\Mcp\Model\Tool\WriteMode;
use Magento\Framework\Exception\LocalizedException;

/**
 * MCP tool `system.config.get` — read effective Stores > Configuration values by field, group or one field across
 * a section's groups, at one scope or across every website or store view. The reading, the secret rule and the
 * permissions are {@see ConfigReader}'s; this tool only maps arguments and the result.
 *
 * Reads what the admin panel would show the role: `Magento_Config::config` plus the `<resource>` of every section
 * the path reads from. A path no field declares is refused with `-32004`, which is also the answer when the
 * contextual resolver returns `[]`.
 */
class ConfigGet implements ToolInterface, UnderlyingAclAwareInterface, ContextualAclAwareInterface
{
    public const TOOL_NAME = 'system.config.get';
    public const ACL_RESOURCE = 'Magebit_Mcp::tool_system_config_get';

    /**
     * @param ConfigReader $reader
     */
    public function __construct(
        private readonly ConfigReader $reader
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getName(): string
    {
        return self::TOOL_NAME;
    }

    /**
     * @inheritDoc
     */
    public function getTitle(): string
    {
        return 'Get System Configuration Values';
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return 'Read effective Magento system-configuration values: one field '
            . '(`general/country/allow`), every field of a group (`carriers/flatrate`), or one field across '
            . 'a section\'s groups (`payment/*/active`). Values are what Magento applies, including values '
            . 'pinned in app/etc/config.php or env.php. Reads the default scope unless `scope` is `websites` '
            . 'or `stores`; add `scope_code` for one website or store view, or leave it out for every one. '
            . '`detail=full` adds the field label and `option_labels`, a map from each selected value to its label. Passwords, encrypted and secret settings return only '
            . '`is_set`. Text longer than the detail level allows (200 characters, 4000 at full) is cut with '
            . '`length` and `next_offset`; read the rest of one setting with `offset`. At most 200 entries are '
            . 'returned, with `truncated: true` when a narrower path or a `scope_code` is needed. Only settings '
            . 'shown in Stores > Configuration can be read, and only in sections the admin role may open.';
    }

    /**
     * @inheritDoc
     */
    public function getInputSchema(): array
    {
        return Schema::object()
            ->string('path', fn (StringBuilder $s) => $s
                ->pattern('^[A-Za-z0-9_]+(?:/[A-Za-z0-9_*]+)+$')
                ->description('Slash-separated config path: a field (section/group/field), a group '
                    . '(section/group) or one field across a section\'s groups (section/*/field).')
                ->required())
            ->string('scope', fn (StringBuilder $s) => $s
                ->enum(['default', 'websites', 'stores'])
                ->description('Scope level. Defaults to `default`. With `websites` or `stores` and no '
                    . '`scope_code`, every website or store view is read.'))
            ->string('scope_code', fn (StringBuilder $s) => $s
                ->minLength(1)
                ->description('Website / store code. Needs `scope` = `websites` or `stores`.'))
            ->string('detail', fn (StringBuilder $s) => $s
                ->enum([LongText::DETAIL_SUMMARY, LongText::DETAIL_FULL])
                ->description('`summary` (default) gives path, scope, scope code and value; `full` adds the '
                    . 'field label and `option_labels` (value => label).'))
            ->integer('offset', fn (IntegerBuilder $i) => $i
                ->minimum(0)
                ->description('Character to start text values from, to read the rest of a long value '
                    . '(use `next_offset`). Meant for reading one setting.'))
            ->toArray();
    }

    /**
     * @inheritDoc
     */
    public function getAclResource(): string
    {
        return self::ACL_RESOURCE;
    }

    /**
     * @inheritDoc
     */
    public function getUnderlyingAclResource(): ?string
    {
        return 'Magento_Config::config';
    }

    /**
     * @inheritDoc
     */
    public function getContextualAclResources(array $arguments): array
    {
        $rawPath = $arguments['path'] ?? null;
        if (!is_string($rawPath) || $rawPath === '') {
            return [];
        }
        // Null (undeclared path, or a section without a resource) is refused in execute(). An error is not caught:
        // the caller refuses a call whose section permission cannot be resolved.
        return $this->reader->resourcesFor($rawPath) ?? [];
    }

    /**
     * @inheritDoc
     */
    public function getWriteMode(): WriteMode
    {
        return WriteMode::READ;
    }

    /**
     * @inheritDoc
     */
    public function getConfirmationRequired(): bool
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    public function execute(array $arguments): ToolResultInterface
    {
        $rawPath = $arguments['path'] ?? '';
        $path = is_string($rawPath) ? $rawPath : '';
        if ($path === '') {
            throw new LocalizedException(__('Parameter "path" is required.'));
        }
        $rawScope = $arguments['scope'] ?? ConfigReader::SCOPE_DEFAULT;
        $scope = is_string($rawScope) ? $rawScope : '';
        $rawScopeCode = $arguments['scope_code'] ?? null;
        $scopeCode = is_string($rawScopeCode) && $rawScopeCode !== '' ? $rawScopeCode : null;
        $rawDetail = $arguments['detail'] ?? LongText::DETAIL_SUMMARY;
        $detail = $rawDetail === LongText::DETAIL_FULL ? LongText::DETAIL_FULL : LongText::DETAIL_SUMMARY;
        $rawOffset = $arguments['offset'] ?? 0;
        $offset = is_numeric($rawOffset) ? max(0, (int) $rawOffset) : 0;

        $result = $this->reader->read($path, $scope, $scopeCode, $detail, $offset);
        $payload = $result;
        if ($result['truncated']) {
            $payload['hint'] = sprintf(
                'Only the first %d entries are returned. Narrow the request with a more specific `path`, or '
                . 'a `scope_code` to read one website or store view.',
                ConfigReader::ENTRY_CAP
            );
        }

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new LocalizedException(__('Failed to encode the configuration values as JSON.'));
        }

        return ToolResult::text($json, [
            'path' => $path,
            'scope' => $scope,
            'scope_code' => $scopeCode,
            'detail' => $detail,
            'entries' => count($result['entries']),
            'truncated' => $result['truncated'],
        ]);
    }
}
