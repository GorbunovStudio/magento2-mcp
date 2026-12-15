<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\Tool;

use Magebit\Mcp\Model\Tool\DisabledToolsPin;
use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Config\Model\Placeholder\Environment;
use Magento\Config\Model\Placeholder\PlaceholderFactory;
use Magento\Framework\App\DeploymentConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The turned-off list counts as pinned for a file pin and for every spelling of the environment variable that
 * Magento's environment config source applies.
 */
class DisabledToolsPinTest extends TestCase
{
    private const UPPER = 'CONFIG__DEFAULT__MAGEBIT_MCP__TOOLS__DISABLED';
    private const MIXED = 'CONFIG__DEFAULT__magebit_mcp__tools__disabled';

    protected function tearDown(): void
    {
        unset($_ENV[self::UPPER], $_ENV[self::MIXED]);
    }

    public function testAFilePinCounts(): void
    {
        self::assertTrue($this->pin(true)->isPinned());
    }

    public function testNoPinAtAll(): void
    {
        self::assertFalse($this->pin(false)->isPinned());
    }

    #[DataProvider('environmentSpellings')]
    public function testAnEnvironmentVariableCountsInEverySpellingAndWhenEmpty(string $name, string $value): void
    {
        $_ENV[$name] = $value;

        self::assertTrue($this->pin(false)->isPinned());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function environmentSpellings(): array
    {
        return [
            'upper case' => [self::UPPER, 'system.log.tail'],
            'mixed case' => [self::MIXED, 'system.log.tail'],
            'explicitly empty' => [self::MIXED, ''],
        ];
    }

    /**
     * @param bool $fileReadOnly
     * @return DisabledToolsPin
     */
    private function pin(bool $fileReadOnly): DisabledToolsPin
    {
        $checker = $this->createMock(SettingChecker::class);
        $checker->method('isReadOnly')->willReturn($fileReadOnly);
        $factory = $this->createMock(PlaceholderFactory::class);
        $factory->method('create')->willReturn(new Environment($this->createMock(DeploymentConfig::class)));

        return new DisabledToolsPin($checker, $factory);
    }
}
