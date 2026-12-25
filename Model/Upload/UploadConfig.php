<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Upload;

use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * The Image Uploads settings. Like `ModuleConfig::getChangeLifetimeSeconds()`, a non-numeric value counts as the
 * default and a value outside the range as the nearest limit.
 */
class UploadConfig
{
    public const MIN_LINK_LIFETIME_MINUTES = 5;
    public const MAX_LINK_LIFETIME_MINUTES = 120;
    private const DEFAULT_LINK_LIFETIME_MINUTES = 30;
    private const DEFAULT_MAX_SIZE_MB = 5;
    private const MAX_SIZE_MB = 20;
    private const DEFAULT_MAX_DIMENSION_PX = 3000;
    private const MIN_DIMENSION_PX = 500;
    private const MAX_DIMENSION_PX = 10000;
    private const DEFAULT_JPEG_QUALITY = 85;
    private const MIN_JPEG_QUALITY = 60;
    private const MAX_JPEG_QUALITY = 95;

    private const XML_PATH_LINK_LIFETIME = 'magebit_mcp/image_upload/link_lifetime_minutes';
    private const XML_PATH_MAX_SIZE = 'magebit_mcp/image_upload/max_size_mb';
    private const XML_PATH_MAX_DIMENSION = 'magebit_mcp/image_upload/max_dimension_px';
    private const XML_PATH_JPEG_QUALITY = 'magebit_mcp/image_upload/jpeg_quality';

    /**
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(private readonly ScopeConfigInterface $scopeConfig)
    {
    }

    /**
     * @return int
     */
    public function getLinkLifetimeSeconds(): int
    {
        return $this->read(
            self::XML_PATH_LINK_LIFETIME,
            self::DEFAULT_LINK_LIFETIME_MINUTES,
            self::MIN_LINK_LIFETIME_MINUTES,
            self::MAX_LINK_LIFETIME_MINUTES
        ) * 60;
    }

    /**
     * @return int
     */
    public function getMaxBytes(): int
    {
        return $this->read(self::XML_PATH_MAX_SIZE, self::DEFAULT_MAX_SIZE_MB, 1, self::MAX_SIZE_MB) * 1024 * 1024;
    }

    /**
     * @return int
     */
    public function getMaxDimension(): int
    {
        return $this->read(
            self::XML_PATH_MAX_DIMENSION,
            self::DEFAULT_MAX_DIMENSION_PX,
            self::MIN_DIMENSION_PX,
            self::MAX_DIMENSION_PX
        );
    }

    /**
     * @return int
     */
    public function getJpegQuality(): int
    {
        return $this->read(
            self::XML_PATH_JPEG_QUALITY,
            self::DEFAULT_JPEG_QUALITY,
            self::MIN_JPEG_QUALITY,
            self::MAX_JPEG_QUALITY
        );
    }

    /**
     * @param string $path
     * @param int $default
     * @param int $min
     * @param int $max
     * @return int
     */
    private function read(string $path, int $default, int $min, int $max): int
    {
        $value = $this->scopeConfig->getValue($path);

        return min(max(is_numeric($value) ? (int) $value : $default, $min), $max);
    }
}
