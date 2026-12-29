<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Config;

use Magebit\Mcp\Exception\ForbiddenException;
use Magebit\Mcp\Model\Tool\Result\LongText;
use Magento\Config\Model\Config\Structure;
use Magento\Config\Model\Config\Structure\Element\Field;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Throwable;

/**
 * Reads effective Stores > Configuration values for MCP tools: `system.config.get` and the named settings reads
 * other modules build on it.
 *
 * A path names one field (`section/group/field`), a group (`section/group`) or one field in every group of a
 * section (the group segment written as an asterisk), matched against the stored paths the admin structure
 * declares. Values are what
 * Magento applies, so a value pinned in `app/etc/config.php` or `env.php` wins over the database. A field that is
 * encrypted, a password or a secret by name is reported only as set or not set. The reader never opens more than
 * {@see self::ENTRY_CAP} entries; the caller says how to narrow the request when `truncated` is true.
 */
class ConfigReader
{
    public const ENTRY_CAP = 200;
    public const SCOPE_DEFAULT = ScopeConfigInterface::SCOPE_TYPE_DEFAULT;

    private const SECRET_REASONS = ['field_type_sensitive', 'encrypted_backend_model', 'path_keyword_blocked'];

    /**
     * @param Structure $configStructure The adminhtml structure; the plain one is empty on the frontend.
     * @param ConfigReadAcl $readAcl
     * @param SensitiveFieldGuard $sensitiveFieldGuard
     * @param ScopeConfigInterface $scopeConfig
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly Structure $configStructure,
        private readonly ConfigReadAcl $readAcl,
        private readonly SensitiveFieldGuard $sensitiveFieldGuard,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @param string $path A field, a group, or one field across a section's groups.
     * @param string $scope `default`, `websites` or `stores`.
     * @param string|null $scopeCode One website or store view; without it, every website or store view. Needs
     *        a scope other than `default`.
     * @param string $detail `summary` or `full`.
     * @param int $offset Character to start each text value from, to read the rest of a long value.
     * @return array{entries: list<array<string, mixed>>, truncated: bool}
     * @throws ForbiddenException When the path is not a readable setting.
     * @throws LocalizedException When the scope or scope code is unknown.
     */
    public function read(string $path, string $scope, ?string $scopeCode, string $detail, int $offset = 0): array
    {
        $fields = $this->expand($path);
        if ($fields === []) {
            throw $this->notReadable($path);
        }
        $reasons = [];
        foreach ($fields as $field) {
            if ($this->readAcl->resourcesFor($field) === null) {
                throw $this->notReadable($path);
            }
            $reason = $this->sensitiveFieldGuard->rejectionFor($field);
            if ($reason !== null && !in_array($reason, self::SECRET_REASONS, true)) {
                throw $this->notReadable($path);
            }
            $reasons[$field] = $reason;
        }
        $scopes = $this->scopesFor($scope, $scopeCode);

        $entries = [];
        foreach ($fields as $field) {
            foreach ($scopes as $code) {
                if (count($entries) >= self::ENTRY_CAP) {
                    return ['entries' => $entries, 'truncated' => true];
                }
                $entries[] = $this->entry($field, $scope, $code, $reasons[$field] !== null, $detail, $offset);
            }
        }
        return ['entries' => $entries, 'truncated' => false];
    }

    /**
     * The admin resources a role needs to read the path: the union over its fields of the declaring sections'
     * resources.
     *
     * @param string $path
     * @return array<int, string>|null Null when the read must be refused: no declared field, or a section without
     *         a resource.
     */
    public function resourcesFor(string $path): ?array
    {
        $fields = $this->expand($path);
        if ($fields === []) {
            return null;
        }
        $resources = [];
        foreach ($fields as $field) {
            $needed = $this->readAcl->resourcesFor($field);
            if ($needed === null) {
                return null;
            }
            foreach ($needed as $resource) {
                $resources[$resource] = true;
            }
        }
        $list = array_keys($resources);
        sort($list);
        return $list;
    }

    /**
     * @param string $path
     * @return list<string> Stored paths of the declared fields the path names; empty when it names none.
     */
    private function expand(string $path): array
    {
        $declared = array_map('strval', array_keys($this->configStructure->getFieldPaths()));
        if (in_array($path, $declared, true)) {
            return [$path];
        }

        $parts = explode('/', $path);
        if (str_contains($path, '*')) {
            if (count($parts) !== 3 || $parts[1] !== '*' || $parts[0] === '*' || $parts[2] === '*') {
                return [];
            }
            return array_values(array_filter(
                $declared,
                static function (string $candidate) use ($parts): bool {
                    $segments = explode('/', $candidate);
                    return count($segments) >= 3 && $segments[0] === $parts[0] && end($segments) === $parts[2];
                }
            ));
        }

        $prefix = $path . '/';
        return array_values(array_filter(
            $declared,
            static fn (string $candidate): bool => str_starts_with($candidate, $prefix)
        ));
    }

    /**
     * @param string $scope
     * @param string|null $scopeCode
     * @return list<string|null> Scope codes to read; `[null]` for the default scope.
     * @throws LocalizedException
     */
    private function scopesFor(string $scope, ?string $scopeCode): array
    {
        if ($scope === self::SCOPE_DEFAULT) {
            if ($scopeCode !== null && $scopeCode !== '') {
                throw new LocalizedException(
                    __('`scope_code` needs `scope` = `websites` or `stores`.')
                );
            }
            return [null];
        }
        if ($scope === ScopeInterface::SCOPE_WEBSITES) {
            $codes = array_map(
                static fn (WebsiteInterface $website): string => (string) $website->getCode(),
                $this->storeManager->getWebsites()
            );
        } elseif ($scope === ScopeInterface::SCOPE_STORES) {
            $codes = array_map(
                static fn (StoreInterface $store): string => (string) $store->getCode(),
                $this->storeManager->getStores()
            );
        } else {
            throw new LocalizedException(
                __('Unsupported scope "%1". Expected "default", "websites", or "stores".', $scope)
            );
        }
        $codes = array_values($codes);

        if ($scopeCode === null || $scopeCode === '') {
            return $codes;
        }
        if (!in_array($scopeCode, $codes, true)) {
            throw new LocalizedException(__('Unknown %1 code "%2".', rtrim($scope, 's'), $scopeCode));
        }
        return [$scopeCode];
    }

    /**
     * @param string $field
     * @param string $scope
     * @param string|null $scopeCode
     * @param bool $secret
     * @param string $detail
     * @param int $offset
     * @return array<string, mixed>
     */
    private function entry(
        string $field,
        string $scope,
        ?string $scopeCode,
        bool $secret,
        string $detail,
        int $offset
    ): array {
        $value = $this->normalize($this->scopeConfig->getValue($field, $scope, $scopeCode));
        $entry = ['path' => $field, 'scope' => $scope, 'scope_code' => $scopeCode];

        if ($secret) {
            $entry['is_set'] = $value !== null && $value !== '';
            return $entry;
        }

        if (is_string($value)) {
            $entry += LongText::part($value, $detail, $offset);
        } else {
            $entry['value'] = $value;
        }
        if ($detail === LongText::DETAIL_FULL) {
            $entry += $this->labels($field, $value);
        }
        return $entry;
    }

    /**
     * @param string $field
     * @param mixed $value
     * @return array{label?: string, option_labels?: object}
     */
    private function labels(string $field, mixed $value): array
    {
        $element = $this->configStructure->getElementByConfigPath($field);
        if (!$element instanceof Field) {
            return [];
        }
        $labels = ['label' => (string) $element->getLabel()];

        try {
            $options = $this->flattenOptions($element->getOptions());
        } catch (Throwable) {
            return $labels;
        }
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if ($options === [] || !is_string($value) || $value === '') {
            return $labels;
        }
        $selected = [];
        foreach (explode(',', $value) as $item) {
            $item = trim($item);
            if (isset($options[$item])) {
                $selected[$item] = $options[$item];
            }
        }
        if ($selected !== []) {
            // An object, so a lone `0` key stays a map instead of becoming a list.
            $labels['option_labels'] = (object) $selected;
        }
        return $labels;
    }

    /**
     * @param array<mixed> $options Magento option rows, possibly nested in groups.
     * @return array<string, string> Option value => label.
     */
    private function flattenOptions(array $options): array
    {
        $flat = [];
        foreach ($options as $key => $option) {
            if (is_array($option) && array_key_exists('value', $option)) {
                if (is_array($option['value'])) {
                    $flat += $this->flattenOptions($option['value']);
                } elseif (is_scalar($option['value'])) {
                    $flat[(string) $option['value']] = (string) ($option['label'] ?? $option['value']);
                }
            } elseif (is_scalar($option) && !is_int($key)) {
                $flat[(string) $key] = (string) $option;
            }
        }
        return $flat;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private function normalize(mixed $value): mixed
    {
        if ($value === null || is_scalar($value) || is_array($value)) {
            return $value;
        }
        if (is_object($value) && method_exists($value, '__toString')) {
            return (string) $value;
        }
        return null;
    }

    /**
     * @param string $path
     * @return ForbiddenException
     */
    private function notReadable(string $path): ForbiddenException
    {
        return new ForbiddenException(
            (string) __(
                'Path "%1" cannot be read over MCP: it is not a setting shown in Stores > Configuration '
                . 'under a section with an admin permission.',
                $path
            ),
            ['reason' => 'path_not_declared', 'path' => $path]
        );
    }
}
