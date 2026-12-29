<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\Upload;

use Magebit\Mcp\Model\Upload\UploadConfig;
use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UploadConfigTest extends TestCase
{
    /**
     * @return array<string, array{0: mixed, 1: int}>
     */
    public static function lifetimeProvider(): array
    {
        return [
            'default' => [null, 30 * 60],
            'configured' => ['45', 45 * 60],
            'clamped up' => ['1', 5 * 60],
            'clamped down' => ['500', 120 * 60],
            'not a number' => ['abc', 30 * 60],
        ];
    }

    /**
     * @return array<string, array{0: mixed, 1: int}>
     */
    public static function sizeProvider(): array
    {
        return [
            'default' => [null, 5 * 1024 * 1024],
            'configured' => ['8', 8 * 1024 * 1024],
            'clamped up' => ['0', 1024 * 1024],
            'clamped down' => ['50', 20 * 1024 * 1024],
            'not a number' => ['abc', 5 * 1024 * 1024],
        ];
    }

    /**
     * @return array<string, array{0: mixed, 1: int}>
     */
    public static function dimensionProvider(): array
    {
        return [
            'default' => [null, 3000],
            'configured' => ['3500', 3500],
            'clamped up' => ['100', 500],
            'clamped down' => ['20000', 10000],
            'not a number' => ['abc', 3000],
        ];
    }

    /**
     * @return array<string, array{0: mixed, 1: int}>
     */
    public static function jpegQualityProvider(): array
    {
        return [
            'default' => [null, 85],
            'configured' => ['90', 90],
            'clamped up' => ['10', 60],
            'clamped down' => ['100', 95],
            'not a number' => ['abc', 85],
        ];
    }

    #[DataProvider('lifetimeProvider')]
    public function testLinkLifetime(mixed $configured, int $expectedSeconds): void
    {
        $this->assertSame($expectedSeconds, $this->config('link_lifetime_minutes', $configured)->getLinkLifetimeSeconds());
    }

    #[DataProvider('sizeProvider')]
    public function testMaxBytes(mixed $configured, int $expected): void
    {
        $this->assertSame($expected, $this->config('max_size_mb', $configured)->getMaxBytes());
    }

    #[DataProvider('dimensionProvider')]
    public function testMaxDimension(mixed $configured, int $expected): void
    {
        $this->assertSame($expected, $this->config('max_dimension_px', $configured)->getMaxDimension());
    }

    #[DataProvider('jpegQualityProvider')]
    public function testJpegQuality(mixed $configured, int $expected): void
    {
        $this->assertSame($expected, $this->config('jpeg_quality', $configured)->getJpegQuality());
    }

    private function config(string $field, mixed $configured): UploadConfig
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->with('magebit_mcp/image_upload/' . $field)->willReturn($configured);

        return new UploadConfig($scopeConfig);
    }
}
