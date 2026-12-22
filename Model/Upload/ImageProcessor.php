<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Upload;

use Imagick;
use ImagickException;
use ImagickPixel;
use Magebit\Mcp\Exception\UploadRefusedException;

/**
 * Stores a processed copy of an uploaded image: oriented by its EXIF orientation, in sRGB, without metadata, as JPEG
 * at quality 90, or as PNG when it uses transparency, unless a format was requested. Only the first frame is kept.
 *
 * Decoding is bounded: the dimensions are read before decoding, and Imagick's in-memory pixel cache is limited to
 * 256 MiB while the image is decoded and flattened (larger images use ImageMagick's disk cache).
 */
class ImageProcessor
{
    private const ACCEPTED_FORMATS = ['JPEG', 'PNG', 'GIF', 'WEBP', 'BMP', 'TIFF'];
    private const JPEG_QUALITY = 90;
    private const MEMORY_LIMIT_BYTES = 256 * 1024 * 1024;

    /**
     * @param UploadConfig $config
     */
    public function __construct(private readonly UploadConfig $config)
    {
    }

    /**
     * @param string $blob
     * @param string|null $requestedFormat `jpg` or `png`, or null to choose by transparency.
     * @return array{data: string, format: string, width: int, height: int}
     * @throws UploadRefusedException
     */
    public function process(string $blob, ?string $requestedFormat): array
    {
        $maxDimension = $this->config->getMaxDimension();
        $maxBytes = $this->config->getMaxBytes();
        $memoryLimit = Imagick::getResourceLimit(Imagick::RESOURCETYPE_MEMORY);
        $mapLimit = Imagick::getResourceLimit(Imagick::RESOURCETYPE_MAP);

        try {
            $this->assertWithinLimits($blob, $maxDimension);

            Imagick::setResourceLimit(Imagick::RESOURCETYPE_MEMORY, min($memoryLimit, self::MEMORY_LIMIT_BYTES));
            Imagick::setResourceLimit(Imagick::RESOURCETYPE_MAP, 0);

            $source = new Imagick();
            $source->readImageBlob($blob);
            $source->setIteratorIndex(0);
            $image = $source->getImage();
            $image->autoOrient();
            $image->transformImageColorspace(Imagick::COLORSPACE_SRGB);
            $image->stripImage();

            $outputFormat = $requestedFormat ?? ($this->hasTransparency($image) ? 'png' : 'jpg');
            if ($outputFormat === 'jpg') {
                $image->setImageBackgroundColor(new ImagickPixel('white'));
                $image = $image->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
                $image->setImageFormat('jpeg');
                $image->setImageCompressionQuality(self::JPEG_QUALITY);
            } else {
                $image->setImageFormat('png');
            }
            $image->stripImage();
            $this->assertDimension($image->getImageWidth(), $image->getImageHeight(), $maxDimension);
            $data = $image->getImageBlob();
        } catch (ImagickException) {
            throw new UploadRefusedException('The file is not a supported image.', 422);
        } finally {
            Imagick::setResourceLimit(Imagick::RESOURCETYPE_MEMORY, $memoryLimit);
            Imagick::setResourceLimit(Imagick::RESOURCETYPE_MAP, $mapLimit);
        }
        if (strlen($data) > $maxBytes) {
            throw new UploadRefusedException(
                sprintf('The processed image is over %d MB.', intdiv($maxBytes, 1024 * 1024)),
                413
            );
        }

        return [
            'data' => $data,
            'format' => $outputFormat,
            'width' => $image->getImageWidth(),
            'height' => $image->getImageHeight(),
        ];
    }

    /**
     * Reads the dimensions without decoding: of every frame, of the first frame's canvas (flattening for JPEG renders
     * all of it) and of all frames together, since `readImageBlob()` decodes every frame.
     *
     * @param string $blob
     * @param int $maxDimension
     * @return void
     * @throws UploadRefusedException
     * @throws ImagickException
     */
    private function assertWithinLimits(string $blob, int $maxDimension): void
    {
        $probe = new Imagick();
        $probe->pingImageBlob($blob);
        if (!in_array($probe->getImageFormat(), self::ACCEPTED_FORMATS, true)) {
            throw new UploadRefusedException('The file is not a supported image.', 422);
        }

        $pixels = 0;
        foreach ($probe as $index => $frame) {
            $this->assertDimension($frame->getImageWidth(), $frame->getImageHeight(), $maxDimension);
            if ($index === 0) {
                $page = $frame->getImagePage();
                $this->assertDimension($page['width'], $page['height'], $maxDimension);
            }
            $pixels += $frame->getImageWidth() * $frame->getImageHeight();
        }
        if ($pixels > $maxDimension * $maxDimension) {
            throw new UploadRefusedException(
                sprintf('The image has more pixels than %1$d × %1$d.', $maxDimension),
                422
            );
        }
    }

    /**
     * @param int $width
     * @param int $height
     * @param int $maxDimension
     * @return void
     * @throws UploadRefusedException
     */
    private function assertDimension(int $width, int $height, int $maxDimension): void
    {
        if (max($width, $height) > $maxDimension) {
            throw new UploadRefusedException(
                sprintf('The image is over %d px on its longest side.', $maxDimension),
                422
            );
        }
    }

    /**
     * @param Imagick $image
     * @return bool
     */
    private function hasTransparency(Imagick $image): bool
    {
        if (!$image->getImageAlphaChannel()) {
            return false;
        }
        $range = $image->getImageChannelRange(Imagick::CHANNEL_ALPHA);

        return $range['minima'] < Imagick::getQuantum();
    }
}
