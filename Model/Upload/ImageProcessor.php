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
use Magebit\Mcp\Api\LoggerInterface;
use Magebit\Mcp\Exception\UploadRefusedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Stores a processed copy of an uploaded image: oriented by its EXIF orientation, in sRGB, without metadata, as JPEG
 * or as PNG when it uses transparency, unless a format was requested. Only the first frame is kept.
 *
 * Every JPEG is re-encoded at the JPEG Quality setting, progressive, with 4:2:0 chroma subsampling. A PNG is quantized
 * with `pngquant` when the binary is available and its result is smaller; otherwise Imagick's PNG is kept.
 *
 * Decoding is bounded: the dimensions are read before decoding, and Imagick's in-memory pixel cache is limited to
 * 256 MiB while the image is decoded and flattened (larger images use ImageMagick's disk cache).
 */
class ImageProcessor
{
    private const ACCEPTED_FORMATS = ['JPEG', 'PNG', 'GIF', 'WEBP', 'BMP', 'TIFF'];
    private const PNGQUANT_TIMEOUT_SECONDS = 20;
    private const PNGQUANT_QUALITY_NOT_REACHED = 99;
    private const PNGQUANT_SAVING_TOO_SMALL = 98;
    private const MEMORY_LIMIT_BYTES = 256 * 1024 * 1024;

    /**
     * @param UploadConfig $config
     * @param LoggerInterface $logger
     * @param string $pngquantBinary
     */
    public function __construct(
        private readonly UploadConfig $config,
        private readonly LoggerInterface $logger,
        private readonly string $pngquantBinary = 'pngquant'
    ) {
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
            // A CMYK source leaves jpeg:colorspace behind; ImageMagick then ignores the 4:2:0 option at quality 90+.
            $image->deleteImageProperty('jpeg:colorspace');

            $usesTransparency = false;
            $outputFormat = $requestedFormat ?? ($this->hasTransparency($image) ? 'png' : 'jpg');
            if ($outputFormat === 'jpg') {
                $image->setImageBackgroundColor(new ImagickPixel('white'));
                $image = $image->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
                $image->deleteImageProperty('jpeg:colorspace');
                $image->setImageFormat('jpeg');
                $image->setImageCompressionQuality($this->config->getJpegQuality());
                $image->setInterlaceScheme(Imagick::INTERLACE_PLANE);
                $image->setOption('jpeg:sampling-factor', '4:2:0');
            } else {
                $usesTransparency = $this->hasTransparency($image);
                $image->setImageFormat('png');
            }
            $image->stripImage();
            $this->assertDimension($image->getImageWidth(), $image->getImageHeight(), $maxDimension);
            $data = $image->getImageBlob();
            if ($outputFormat === 'png') {
                $data = $this->quantizePng($data, $usesTransparency);
            }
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
     * Replaces Imagick's PNG with `pngquant`'s result. Exit codes 98 (saving too small) and 99 (quality not reached)
     * are ordinary outcomes; a missing binary, a timeout or another exit code is logged. Each keeps Imagick's PNG,
     * as does a result that has lost all the transparency of an image that uses it.
     *
     * @param string $png
     * @param bool $usesTransparency
     * @return string
     */
    private function quantizePng(string $png, bool $usesTransparency): string
    {
        try {
            $process = new Process(
                [$this->pngquantBinary, '--quality=65-90', '--skip-if-larger', '--strip', '-'],
                null,
                null,
                $png,
                self::PNGQUANT_TIMEOUT_SECONDS
            );
            $process->run();
        } catch (ProcessTimedOutException) {
            $this->logger->warning('pngquant timed out; the PNG is stored without quantization.');

            return $png;
        } catch (Throwable $e) {
            $this->logger->warning('pngquant failed to start; the PNG is stored without quantization.', [
                'exception' => $e->getMessage(),
            ]);

            return $png;
        }

        $exitCode = $process->getExitCode();
        if ($exitCode === 0) {
            $quantized = $process->getOutput();
            try {
                return $usesTransparency && !$this->blobHasTransparency($quantized) ? $png : $quantized;
            } catch (ImagickException) {
                return $png;
            }
        }
        if ($exitCode !== self::PNGQUANT_SAVING_TOO_SMALL && $exitCode !== self::PNGQUANT_QUALITY_NOT_REACHED) {
            $this->logger->warning(
                'pngquant failed; the PNG is stored without quantization.',
                ['exit_code' => $exitCode]
            );
        }

        return $png;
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
     * @param string $png
     * @return bool
     * @throws ImagickException
     */
    private function blobHasTransparency(string $png): bool
    {
        $image = new Imagick();
        $image->readImageBlob($png);

        return $this->hasTransparency($image);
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
