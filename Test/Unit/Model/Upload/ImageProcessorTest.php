<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\Upload;

use Magebit\Mcp\Api\LoggerInterface;
use Magebit\Mcp\Exception\UploadRefusedException;
use Magebit\Mcp\Model\Upload\ImageProcessor;
use Magebit\Mcp\Model\Upload\UploadConfig;
use Imagick;
use ImagickPixel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ImageProcessorTest extends TestCase
{
    private const MAX_BYTES = 5 * 1024 * 1024;

    private ImageProcessor $processor;

    /** @var string[] */
    private array $standIns = [];

    protected function setUp(): void
    {
        $this->processor = $this->processor();
    }

    private function processor(
        int $maxDimension = 3000,
        int $maxBytes = self::MAX_BYTES,
        int $jpegQuality = 82,
        ?LoggerInterface $logger = null,
        string $pngquantBinary = 'pngquant'
    ): ImageProcessor {
        return new ImageProcessor(
            $this->createConfiguredMock(
                UploadConfig::class,
                ['getMaxDimension' => $maxDimension, 'getMaxBytes' => $maxBytes, 'getJpegQuality' => $jpegQuality]
            ),
            $logger ?? $this->createStub(LoggerInterface::class),
            $pngquantBinary
        );
    }

    private function image(int $width, int $height, string $format, bool $transparent = false): string
    {
        $image = new Imagick();
        $image->newImage($width, $height, new ImagickPixel($transparent ? 'transparent' : 'red'));
        $image->setImageFormat($format);

        return $image->getImageBlob();
    }

    public function testAnOpaquePngBecomesAJpegAndATransparentOneStaysAPng(): void
    {
        $this->assertSame('jpg', $this->processor->process($this->image(20, 10, 'png'), null)['format']);
        $this->assertSame('png', $this->processor->process($this->image(20, 10, 'png', true), null)['format']);
    }

    public function testARequestedFormatWins(): void
    {
        $this->assertSame('png', $this->processor->process($this->image(20, 10, 'jpeg'), 'png')['format']);
        $flattened = $this->processor->process($this->image(20, 10, 'png', true), 'jpg');
        $this->assertSame('jpg', $flattened['format']);
    }

    public function testAnImageOver3000PixelsIsRefusedBeforeDecoding(): void
    {
        $this->expectException(UploadRefusedException::class);
        $this->expectExceptionCode(422);
        $this->processor->process($this->image(3001, 5, 'png'), null);
    }

    public function testANonImageIsRefused(): void
    {
        $this->expectException(UploadRefusedException::class);
        $this->expectExceptionCode(422);
        $this->processor->process('<?php echo 1;', null);
    }

    public function testExifOrientationIsAppliedAndMetadataIsStripped(): void
    {
        $photo = $this->image(40, 20, 'jpeg');
        // An EXIF segment with the make of the camera and the orientation "rotate 90° clockwise" (6).
        $make = "SECRETCAM\0";
        $directory = pack('v', 2)
            . pack('vvVV', 0x010F, 2, strlen($make), 8 + 2 + 24 + 4)
            . pack('vvVvv', 0x0112, 3, 1, 6, 0)
            . pack('V', 0);
        $exif = "Exif\0\0" . 'II' . pack('v', 42) . pack('V', 8) . $directory . $make;
        $photo = substr($photo, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($photo, 2);
        $this->assertStringContainsString('SECRETCAM', $photo);

        $result = $this->processor->process($photo, null);

        $this->assertSame([20, 40], [$result['width'], $result['height']]);
        $this->assertStringNotContainsString('SECRETCAM', $result['data']);
        $stored = new Imagick();
        $stored->readImageBlob($result['data']);
        $this->assertSame([], $stored->getImageProfiles('*', false));
        $this->assertSame([], $stored->getImageProperties('exif:*'));
    }

    public function testOnlyTheFirstFrameOfAnAnimationIsKept(): void
    {
        $animation = new Imagick();
        foreach (['red', 'green'] as $colour) {
            $frame = new Imagick();
            $frame->newImage(10, 10, new ImagickPixel($colour));
            $frame->setImageFormat('gif');
            $animation->addImage($frame);
        }
        $animation->setFormat('gif');

        $result = $this->processor->process($animation->getImagesBlob(), 'png');

        $stored = new Imagick();
        $stored->readImageBlob($result['data']);
        $this->assertSame(1, $stored->getNumberImages());
        $this->assertSame(['r' => 255, 'g' => 0, 'b' => 0], array_slice($stored->getImagePixelColor(1, 1)->getColor(), 0, 3));
    }

    public function testAnOversizedFirstFrameIsRefusedWhenALaterFrameIsSmall(): void
    {
        $animation = new Imagick();
        foreach ([3001, 200] as $width) {
            $frame = new Imagick();
            $frame->newImage($width, 5, new ImagickPixel('red'));
            $frame->setImageFormat('tiff');
            $animation->addImage($frame);
        }
        $animation->setFormat('tiff');

        $this->expectException(UploadRefusedException::class);
        $this->expectExceptionCode(422);
        $this->processor->process($animation->getImagesBlob(), null);
    }

    public function testAProcessedResultOverTheMaximumSizeIsRefused(): void
    {
        $image = new Imagick();
        $image->newImage(2500, 2500, new ImagickPixel('gray'));
        $image->addNoiseImage(Imagick::NOISE_RANDOM);
        $image->setImageFormat('png');
        $blob = $image->getImageBlob();
        $maxBytes = 1024 * 1024;
        $this->assertGreaterThan($maxBytes, strlen($blob));

        $this->expectException(UploadRefusedException::class);
        $this->expectExceptionCode(413);
        $this->processor(3000, $maxBytes)->process($blob, 'png');
    }

    public function testAConfiguredDimensionLimitApplies(): void
    {
        $this->assertSame(3500, $this->processor(4000)->process($this->image(3500, 5, 'png'), null)['width']);

        $this->expectException(UploadRefusedException::class);
        $this->expectExceptionMessage('over 1000 px');
        $this->processor(1000)->process($this->image(1001, 5, 'png'), null);
    }

    public function testASmallFrameOnALargeCanvasIsRefusedBeforeDecoding(): void
    {
        $frame = new Imagick();
        $frame->newImage(200, 100, new ImagickPixel('red'));
        $frame->setImageFormat('gif');
        $frame->setImagePage(3100, 500, 0, 0);

        $this->expectException(UploadRefusedException::class);
        $this->expectExceptionCode(422);
        $this->expectExceptionMessage('over 3000 px');
        $this->processor->process($frame->getImageBlob(), null);
    }

    public function testFramesThatTogetherHaveMorePixelsThanTheLimitSquaredAreRefused(): void
    {
        $animation = new Imagick();
        for ($i = 0; $i < 3; $i++) {
            $frame = new Imagick();
            $frame->newImage(500, 400, new ImagickPixel('red'));
            $frame->setImageFormat('tiff');
            $animation->addImage($frame);
        }
        $animation->setFormat('tiff');

        $this->expectException(UploadRefusedException::class);
        $this->expectExceptionMessage('more pixels');
        $this->processor(500)->process($animation->getImagesBlob(), null);
    }

    public function testATransparentImageRequestedAsJpegIsFlattenedOnWhite(): void
    {
        $result = $this->processor->process($this->image(20, 10, 'png', true), 'jpg');

        $stored = new Imagick();
        $stored->readImageBlob($result['data']);
        $this->assertSame('JPEG', $stored->getImageFormat());
        $this->assertSame(['r' => 255, 'g' => 255, 'b' => 255], array_slice($stored->getImagePixelColor(1, 1)->getColor(), 0, 3));
    }

    public function testThePixelCacheLimitsAreRestoredAfterASuccessAndAfterARefusal(): void
    {
        $memory = Imagick::getResourceLimit(Imagick::RESOURCETYPE_MEMORY);
        $map = Imagick::getResourceLimit(Imagick::RESOURCETYPE_MAP);

        $this->processor->process($this->image(20, 10, 'png'), null);
        try {
            $this->processor(500)->process($this->image(20, 10, 'png'), 'png');
            $this->processor->process('not an image', null);
        } catch (UploadRefusedException) {
        }

        $this->assertSame($memory, Imagick::getResourceLimit(Imagick::RESOURCETYPE_MEMORY));
        $this->assertSame($map, Imagick::getResourceLimit(Imagick::RESOURCETYPE_MAP));
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function qualityProvider(): array
    {
        return ['default' => [82], 'quality 90' => [90]];
    }

    #[DataProvider('qualityProvider')]
    public function testAJpegIsStoredAtTheConfiguredQualityProgressiveAndSubsampled(int $quality): void
    {
        $result = $this->processor(jpegQuality: $quality)->process($this->image(64, 64, 'png'), null);

        $this->assertJpegSettings($result['data'], $quality);
    }

    public function testAJpegUploadIsReEncodedAtTheConfiguredQualityWithoutMetadata(): void
    {
        $blob = $this->jpegWithExifAndGps();
        $upload = new Imagick();
        $upload->readImageBlob($blob);
        $this->assertSame('SECRETCAM', $upload->getImageProperty('exif:Make'));
        $this->assertSame(70, $upload->getImageCompressionQuality());
        $this->assertNotEmpty($upload->getImageProperty('exif:GPSLatitudeRef'));

        $result = $this->processor(jpegQuality: 85)->process($blob, null);

        $this->assertJpegSettings($result['data'], 85);
        $this->assertStringNotContainsString('SECRETCAM', $result['data']);
        $this->assertStringNotContainsString('Exif', $result['data']);
        $stored = new Imagick();
        $stored->readImageBlob($result['data']);
        $this->assertSame([], $stored->getImageProfiles('*', false));
        $this->assertSame([], $stored->getImageProperties('exif:*'));
    }

    public function testACmykJpegIsStoredSubsampledAtQuality90(): void
    {
        $upload = new Imagick();
        $upload->newPseudoImage(64, 64, 'radial-gradient:red-blue');
        $upload->transformImageColorspace(Imagick::COLORSPACE_CMYK);
        $upload->setImageFormat('jpeg');
        $upload->setImageCompressionQuality(95);

        $result = $this->processor(jpegQuality: 90)->process($upload->getImageBlob(), null);

        $this->assertJpegSettings($result['data'], 90);
    }

    /**
     * A transparent output for a transparent image and an opaque output for an opaque image are stored; an opaque
     * output for a transparent image is not.
     *
     * @return array<string, array{0: bool, 1: bool, 2: ?string, 3: bool}>
     */
    public static function quantizedTransparencyProvider(): array
    {
        return [
            'opaque result, transparent image, automatic format' => [true, false, null, false],
            'opaque result, transparent image, png requested' => [true, false, 'png', false],
            'transparent result, transparent image' => [true, true, null, true],
            'opaque result, opaque image, png requested' => [false, false, 'png', true],
        ];
    }

    #[DataProvider('quantizedTransparencyProvider')]
    public function testQuantizedPngIsStoredUnlessItLosesAllTransparency(
        bool $transparentImage,
        bool $transparentResult,
        ?string $format,
        bool $resultStored
    ): void {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');
        $quantized = $this->image(20, 10, 'png', $transparentResult);
        $standIn = $this->standIn(0, $quantized);

        $result = $this->processor(logger: $logger, pngquantBinary: $standIn)
            ->process($this->image(20, 10, 'png', $transparentImage), $format);

        $this->assertSame('png', $result['format']);
        if ($resultStored) {
            $this->assertSame($quantized, $result['data']);
        } else {
            $this->assertNotSame($quantized, $result['data']);
            $stored = new Imagick();
            $stored->readImageBlob($result['data']);
            $this->assertTrue($stored->getImageAlphaChannel());
            $this->assertLessThan(Imagick::getQuantum(), $stored->getImageChannelRange(Imagick::CHANNEL_ALPHA)['minima']);
        }
    }

    private function jpegWithExifAndGps(): string
    {
        $source = new Imagick();
        $source->newImage(64, 64, new ImagickPixel('red'));
        $source->setImageFormat('jpeg');
        $source->setImageCompressionQuality(70);
        $jpeg = $source->getImageBlob();
        $make = "SECRETCAM\0";
        // IFD0 at 8 holds the make (string at 38) and a pointer to the GPS IFD at 48, which holds GPSLatitudeRef.
        $ifd0 = pack('v', 2)
            . pack('vvVV', 0x010F, 2, strlen($make), 38)
            . pack('vvVV', 0x8825, 4, 1, 48)
            . pack('V', 0);
        $gps = pack('v', 1) . pack('vvV', 0x0001, 2, 2) . "N\0\0\0" . pack('V', 0);
        $exif = "Exif\0\0" . 'II' . pack('v', 42) . pack('V', 8) . $ifd0 . $make . $gps;

        return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);
    }

    public function testATransparentGradientPngIsQuantizedByPngquant(): void
    {
        if (trim((string) shell_exec('command -v pngquant')) === '') {
            $this->markTestSkipped('pngquant is not installed.');
        }
        $gradient = new Imagick();
        $gradient->newPseudoImage(200, 200, 'gradient:red-blue');
        $gradient->setImageAlphaChannel(Imagick::ALPHACHANNEL_SET);
        $gradient->evaluateImage(Imagick::EVALUATE_MULTIPLY, 0.5, Imagick::CHANNEL_ALPHA);
        $gradient->setImageFormat('png32');
        $blob = $gradient->getImageBlob();

        $result = $this->processor()->process($blob, 'png');

        $stored = new Imagick();
        $stored->readImageBlob($result['data']);
        $this->assertSame(Imagick::IMGTYPE_PALETTEMATTE, $stored->getImageType());
        $this->assertLessThan(strlen($blob), strlen($result['data']));
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function ordinaryExitCodeProvider(): array
    {
        return ['saving too small' => [98], 'quality not reached' => [99]];
    }

    #[DataProvider('ordinaryExitCodeProvider')]
    public function testPngquantDecliningKeepsImagicksPngWithoutALog(int $exitCode): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');
        $blob = $this->image(20, 10, 'png', true);

        $result = $this->processor(
            logger: $logger,
            pngquantBinary: $this->standIn($exitCode)
        )->process($blob, 'png');

        $this->assertSame('png', $result['format']);
        $this->assertStringStartsWith("\x89PNG", $result['data']);
    }

    public function testAMissingPngquantKeepsImagicksPngAndLogsAWarning(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        $result = $this->processor(
            logger: $logger,
            pngquantBinary: '/nonexistent/pngquant'
        )->process($this->image(20, 10, 'png', true), 'png');

        $this->assertSame('png', $result['format']);
        $this->assertStringStartsWith("\x89PNG", $result['data']);
    }

    private function assertJpegSettings(string $data, int $quality): void
    {
        $jpeg = new Imagick();
        $jpeg->readImageBlob($data);
        $this->assertSame('JPEG', $jpeg->getImageFormat());
        $this->assertSame($quality, $jpeg->getImageCompressionQuality());
        // A progressive JPEG has an SOF2 marker; entropy-coded data never holds a bare 0xFF 0xC2.
        $this->assertStringContainsString("\xFF\xC2", $data);
        $this->assertSame('2x2,1x1,1x1', $jpeg->getImageProperty('jpeg:sampling-factor'));
    }

    private function standIn(int $exitCode, ?string $output = null): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'pngquant');
        $outputFile = '';
        if ($output !== null) {
            $outputFile = $path . '.out';
            file_put_contents($outputFile, $output);
            $this->standIns[] = $outputFile;
            $outputFile = 'cat ' . escapeshellarg($outputFile) . "\n";
        }
        file_put_contents($path, "#!/bin/sh\ncat > /dev/null\n{$outputFile}exit $exitCode\n");
        chmod($path, 0700);
        $this->standIns[] = $path;

        return $path;
    }

    protected function tearDown(): void
    {
        array_map('unlink', $this->standIns);
        $this->standIns = [];
    }
}
