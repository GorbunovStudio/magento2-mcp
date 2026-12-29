<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\Config;

use Magebit\Mcp\Exception\ForbiddenException;
use Magebit\Mcp\Model\Config\ConfigReader;
use Magebit\Mcp\Model\Config\ConfigReadAcl;
use Magebit\Mcp\Model\Config\SensitiveFieldGuard;
use Magento\Config\Model\Config\Backend\Encrypted;
use Magento\Config\Model\Config\Structure;
use Magento\Config\Model\Config\Structure\Element\Field;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ConfigReaderTest extends TestCase
{
    /**
     * @var array<string, array{type?: string, backend?: string, label?: string, options?: array<int, array<string, string>>}>
     */
    private array $fields = [];

    /**
     * @var array<string, array<string, mixed>> Stored value per path, keyed by scope code ('' for default).
     */
    private array $values = [];

    /**
     * @var array<int, string>
     */
    private array $websites = ['base', 'second'];

    /**
     * @var array<int, string>
     */
    private array $stores = ['default'];

    /**
     * @phpstan-var ScopeConfigInterface&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private ScopeConfigInterface&MockObject $scopeConfig;

    protected function setUp(): void
    {
        $this->scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $this->scopeConfig->method('getValue')->willReturnCallback(
            fn (string $path, string $scope, ?string $code): mixed => $this->values[$path][(string) $code] ?? null
        );
        $this->fields = [
            'carriers/flatrate/active' => ['label' => 'Enabled'],
            'carriers/flatrate/title' => ['label' => 'Title'],
            'carriers/flatrate/password' => ['type' => 'password'],
            'carriers/tablerate/active' => ['label' => 'Enabled'],
            'carriers/tablerate/title' => ['label' => 'Title'],
            'carriers/tablerate/secret_note' => ['backend' => Encrypted::class],
            'general/country/allow' => ['label' => 'Allow Countries', 'options' => [
                ['value' => 'US', 'label' => 'United States'],
                ['value' => 'CA', 'label' => 'Canada'],
            ]],
            'general/country/default' => ['label' => 'Default Country', 'options' => [
                ['value' => 'US', 'label' => 'United States'],
                ['value' => 'CA', 'label' => 'Canada'],
            ]],
            'general/store_information/name' => ['label' => 'Store Name'],
            'magebit_mcp/tools/disabled' => ['label' => 'Disabled tools'],
        ];
    }

    public function testOneFieldAtDefaultScope(): void
    {
        $this->values['general/country/allow'][''] = 'US,CA';

        $result = $this->reader()->read('general/country/allow', 'default', null, 'summary');

        self::assertSame([
            ['path' => 'general/country/allow', 'scope' => 'default', 'scope_code' => null, 'value' => 'US,CA'],
        ], $result['entries']);
        self::assertFalse($result['truncated']);
    }

    public function testAGroupGivesOneEntryPerFieldWithSecretsAsSetOnly(): void
    {
        $this->values['carriers/flatrate/active'][''] = '1';
        $this->values['carriers/flatrate/password'][''] = 'enc-value';

        $entries = $this->reader()->read('carriers/flatrate', 'default', null, 'summary')['entries'];

        self::assertSame(
            ['carriers/flatrate/active', 'carriers/flatrate/title', 'carriers/flatrate/password'],
            array_column($entries, 'path')
        );
        self::assertSame(['path' => 'carriers/flatrate/password', 'scope' => 'default', 'scope_code' => null, 'is_set' => true], $entries[2]);
    }

    public function testOneFieldAcrossASectionsGroups(): void
    {
        $paths = array_column($this->reader()->read('carriers/*/active', 'default', null, 'summary')['entries'], 'path');

        self::assertSame(['carriers/flatrate/active', 'carriers/tablerate/active'], $paths);
    }

    public function testEveryWebsiteWithoutAScopeCode(): void
    {
        $this->values['carriers/flatrate/active']['base'] = '1';
        $this->values['carriers/flatrate/active']['second'] = '0';

        $entries = $this->reader()->read('carriers/flatrate/active', 'websites', null, 'summary')['entries'];

        self::assertSame(
            [
                ['path' => 'carriers/flatrate/active', 'scope' => 'websites', 'scope_code' => 'base', 'value' => '1'],
                ['path' => 'carriers/flatrate/active', 'scope' => 'websites', 'scope_code' => 'second', 'value' => '0'],
            ],
            $entries
        );
    }

    public function testOneStoreView(): void
    {
        $entries = $this->reader()->read('general/store_information/name', 'stores', 'default', 'summary')['entries'];

        self::assertCount(1, $entries);
        self::assertSame('default', $entries[0]['scope_code']);
    }

    public function testUnknownScopeCodeNamesTheCode(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Unknown website code "nope"');

        $this->reader()->read('carriers/flatrate/active', 'websites', 'nope', 'summary');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedPathProvider(): array
    {
        return [
            'undeclared field' => ['carriers/flatrate/nothing'],
            'undeclared section' => ['nowhere/group/field'],
            'module settings' => ['magebit_mcp/tools/disabled'],
            'module group' => ['magebit_mcp/tools'],
            'star in the wrong place' => ['carriers/flatrate/*'],
            'star as section' => ['*/flatrate/active'],
        ];
    }

    /**
     * @param string $path
     * @return void
     */
    #[DataProvider('refusedPathProvider')]
    public function testUndeclaredAndModulePathsAreRefused(string $path): void
    {
        $this->scopeConfig->expects(self::never())->method('getValue');
        $this->expectException(ForbiddenException::class);

        $this->reader()->read($path, 'default', null, 'summary');
    }

    public function testSecretFieldsReturnOnlyWhetherTheyAreSetAtBothLevels(): void
    {
        $this->values['carriers/tablerate/secret_note'][''] = 'enc';
        $this->values['carriers/flatrate/password'][''] = '';

        foreach (['summary', 'full'] as $detail) {
            $set = $this->reader()->read('carriers/tablerate/secret_note', 'default', null, $detail)['entries'][0];
            $unset = $this->reader()->read('carriers/flatrate/password', 'default', null, $detail)['entries'][0];

            self::assertTrue($set['is_set']);
            self::assertFalse($unset['is_set']);
            foreach ([$set, $unset] as $entry) {
                self::assertArrayNotHasKey('value', $entry);
                self::assertArrayNotHasKey('option_labels', $entry);
            }
        }
    }

    public function testOptionLabelsAndFieldLabelAtFullDetail(): void
    {
        $this->values['general/country/allow'][''] = 'US, CA';
        $this->values['general/country/default'][''] = 'US';

        $entry = $this->reader()->read('general/country/default', 'default', null, 'full')['entries'][0];
        self::assertSame('US', $entry['value']);
        self::assertSame('Default Country', $entry['label']);
        self::assertSame('{"US":"United States"}', json_encode($entry['option_labels']));

        $multi = $this->reader()->read('general/country/allow', 'default', null, 'full')['entries'][0];
        self::assertSame('{"US":"United States","CA":"Canada"}', json_encode($multi['option_labels']));

        $summary = $this->reader()->read('general/country/default', 'default', null, 'summary')['entries'][0];
        self::assertArrayNotHasKey('label', $summary);
        self::assertArrayNotHasKey('option_labels', $summary);
    }

    public function testAValueWithoutAnOptionDoesNotShiftTheLabelsOfTheOthers(): void
    {
        $this->values['general/country/allow'][''] = 'US,ZZ,CA';

        $entry = $this->reader()->read('general/country/allow', 'default', null, 'full')['entries'][0];

        self::assertSame('{"US":"United States","CA":"Canada"}', json_encode($entry['option_labels']));
    }

    public function testAYesNoValueOfZeroKeepsItsLabelAsAnObject(): void
    {
        $this->fields['carriers/flatrate/active']['options'] = [
            ['value' => '1', 'label' => 'Yes'],
            ['value' => '0', 'label' => 'No'],
        ];
        $this->values['carriers/flatrate/active'][''] = '0';

        $entry = $this->reader()->read('carriers/flatrate/active', 'default', null, 'full')['entries'][0];

        self::assertSame('{"0":"No"}', json_encode($entry['option_labels']));
    }

    public function testANumericValueKeepsItsOptionLabel(): void
    {
        $this->fields['carriers/flatrate/active']['options'] = [
            ['value' => '1405952', 'label' => 'Rule'],
        ];
        $this->values['carriers/flatrate/active'][''] = 1405952;

        $entry = $this->reader()->read('carriers/flatrate/active', 'default', null, 'full')['entries'][0];

        self::assertSame('{"1405952":"Rule"}', json_encode($entry['option_labels']));
    }

    public function testAScopeCodeAtTheDefaultScopeIsRefusedAndNothingIsRead(): void
    {
        $this->scopeConfig->expects(self::never())->method('getValue');
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('`scope_code` needs `scope` = `websites` or `stores`.');

        $this->reader()->read('carriers/flatrate/active', 'default', 'second', 'summary');
    }

    public function testALongValueIsReadInParts(): void
    {
        $this->values['general/store_information/name'][''] = str_repeat('a', 9000);

        $first = $this->reader()->read('general/store_information/name', 'default', null, 'full')['entries'][0];
        self::assertIsString($first['value']);
        self::assertSame(4000, strlen($first['value']));
        self::assertSame(9000, $first['length']);
        self::assertSame(4000, $first['next_offset']);

        $second = $this->reader()->read('general/store_information/name', 'default', null, 'full', 4000)['entries'][0];
        self::assertIsString($second['value']);
        self::assertSame(4000, strlen($second['value']));
        self::assertSame(8000, $second['next_offset']);
    }

    public function testMoreThanTwoHundredEntriesAreCutAndFlagged(): void
    {
        $this->websites = [];
        for ($i = 1; $i <= 250; $i++) {
            $this->websites[] = 'site' . $i;
        }

        $result = $this->reader()->read('carriers/flatrate/active', 'websites', null, 'summary');

        self::assertCount(200, $result['entries']);
        self::assertTrue($result['truncated']);
    }

    public function testExactlyTwoHundredEntriesAreNotTruncated(): void
    {
        $this->websites = [];
        for ($i = 1; $i <= 200; $i++) {
            $this->websites[] = 'site' . $i;
        }

        $result = $this->reader()->read('carriers/flatrate/active', 'websites', null, 'summary');

        self::assertCount(200, $result['entries']);
        self::assertFalse($result['truncated']);
    }

    public function testAFieldWithoutAUsablePermissionIsRefusedAndNothingIsRead(): void
    {
        $this->scopeConfig->expects(self::never())->method('getValue');
        $this->expectException(ForbiddenException::class);

        $this->reader(['carriers/tablerate/title' => null])->read('carriers/*/title', 'default', null, 'summary');
    }

    public function testResourcesAreTheUnionOverTheExpandedFields(): void
    {
        self::assertSame(
            ['Mod::carriers', 'Mod::general'],
            $this->reader(['carriers/tablerate/title' => ['Mod::general']])->resourcesFor('carriers/*/title')
        );
        self::assertSame(['Mod::carriers'], $this->reader()->resourcesFor('carriers/flatrate'));
    }

    public function testResourcesAreNullWhenTheReadMustBeRefused(): void
    {
        self::assertNull($this->reader()->resourcesFor('carriers/flatrate/nothing'));
        self::assertNull($this->reader(['carriers/tablerate/title' => null])->resourcesFor('carriers/*/title'));
    }

    /**
     * @param array<string, array<int, string>|null> $resourceOverrides Resources by stored path; null refuses it.
     * @return ConfigReader
     */
    private function reader(array $resourceOverrides = []): ConfigReader
    {
        $structure = $this->createMock(Structure::class);
        $paths = [];
        foreach (array_keys($this->fields) as $path) {
            $paths[$path] = [$path];
        }
        $structure->method('getFieldPaths')->willReturn($paths);
        $structure->method('getElementByConfigPath')->willReturnCallback(
            fn (string $path): ?Field => isset($this->fields[$path]) ? $this->field($this->fields[$path]) : null
        );

        $acl = $this->createMock(ConfigReadAcl::class);
        $acl->method('resourcesFor')->willReturnCallback(
            static function (string $path) use ($resourceOverrides): ?array {
                if (array_key_exists($path, $resourceOverrides)) {
                    return $resourceOverrides[$path];
                }
                return ['Mod::' . explode('/', $path)[0]];
            }
        );

        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getWebsites')->willReturnCallback(fn (): array => array_map(
            function (string $code): WebsiteInterface {
                $website = $this->createMock(WebsiteInterface::class);
                $website->method('getCode')->willReturn($code);
                return $website;
            },
            $this->websites
        ));
        $storeManager->method('getStores')->willReturnCallback(fn (): array => array_map(
            function (string $code): StoreInterface {
                $store = $this->createMock(StoreInterface::class);
                $store->method('getCode')->willReturn($code);
                return $store;
            },
            $this->stores
        ));

        return new ConfigReader(
            $structure,
            $acl,
            new SensitiveFieldGuard($structure, ['magebit_mcp']),
            $this->scopeConfig,
            $storeManager
        );
    }

    /**
     * @param array{type?: string, backend?: string, label?: string, options?: array<int, array<string, string>>} $definition
     * @return Field
     */
    private function field(array $definition): Field
    {
        $field = $this->createMock(Field::class);
        $field->method('getType')->willReturn($definition['type'] ?? 'text');
        $field->method('getAttribute')->willReturnCallback(
            static fn (string $name): ?string => $name === 'backend_model' ? ($definition['backend'] ?? null) : null
        );
        $field->method('getLabel')->willReturn($definition['label'] ?? '');
        $field->method('getOptions')->willReturn($definition['options'] ?? []);
        return $field;
    }
}
