<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\Config;

use Magebit\Mcp\Model\Config\ModuleConfig;
use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ModuleConfigChangeLifetimeTest extends TestCase
{
    /**
     * @return array<string, array{mixed, int}>
     */
    public static function lifetimes(): array
    {
        return [
            'unset' => [null, 900],
            'five' => ['5', 300],
            'zero clamped to one' => ['0', 60],
            'too long clamped to sixty' => ['120', 3600],
            'non-scalar' => [['x'], 900],
            'non-numeric text' => ['abc', 900],
            'empty' => ['', 900],
        ];
    }

    #[DataProvider('lifetimes')]
    public function testLifetimeInSeconds(mixed $stored, int $expected): void
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->with(ModuleConfig::XML_PATH_CHANGE_LIFETIME_MINUTES)->willReturn($stored);

        self::assertSame($expected, (new ModuleConfig($scopeConfig))->getChangeLifetimeSeconds());
    }
}
