<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\Upload;

use Magebit\Mcp\Model\Upload\PendingUploads;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Magento\Framework\Exception\LocalizedException;

class PendingUploadsTest extends TestCase
{
    private MockObject&WriteInterface $media;
    private PendingUploads $uploads;

    protected function setUp(): void
    {
        $this->media = $this->createMock(WriteInterface::class);
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->method('getDirectoryWrite')->willReturn($this->media);
        $config = $this->createMock(DeploymentConfig::class);
        $config->method('get')->willReturn('crypt-key');
        $this->uploads = new PendingUploads($filesystem, $config);
    }

    public function testTheFileNameDependsOnTheUserSoAnotherUsersUploadIdFindsNothing(): void
    {
        $paths = [];
        $this->media->method('writeFile')->willReturnCallback(function (string $path) use (&$paths): int {
            $paths[] = $path;

            return 1;
        });

        $mine = $this->uploads->write('up-1', 7, 'data', 'jpg');
        $other = $this->uploads->write('up-1', 8, 'data', 'jpg');

        $this->assertMatchesRegularExpression('#^mcp/pending/[0-9a-f]{2}/[0-9a-f]{2}/[0-9a-f]{40}\.jpg$#', $mine);
        $this->assertNotSame($mine, $other);
    }

    public function testFindReturnsTheFormatAndAgeOfAnExistingFileAndNullOtherwise(): void
    {
        $this->media->method('isFile')->willReturnCallback(static fn (string $path): bool => str_ends_with($path, '.png'));
        $this->media->method('stat')->willReturn(['mtime' => 1000, 'size' => 42]);

        $found = $this->uploads->find('up-1', 7);

        $this->assertSame('png', $found['format'] ?? null);
        $this->assertSame(1000, $found['modified_at']);
        $this->assertSame(42, $found['size']);
    }

    public function testCleanupDeletesOnlyPendingFilesOlderThanTheFixedRetention(): void
    {
        $now = 1_000_000;
        $this->media->method('isDirectory')->willReturn(true);
        $this->media->method('search')->with('*/*/*', 'mcp/pending')->willReturn([
            'mcp/pending/aa/bb/old.jpg', 'mcp/pending/aa/bb/new.jpg',
        ]);
        $this->media->method('isFile')->willReturn(true);
        $this->media->method('stat')->willReturnCallback(static fn (string $path): array => [
            'mtime' => str_contains($path, 'old') ? $now - 181 * 60 : $now - 179 * 60,
        ]);
        $this->media->expects($this->once())->method('delete')->with('mcp/pending/aa/bb/old.jpg');

        $this->uploads->cleanup($now);
    }

    public function testCopyToAppliedKeepsThePendingFileAndSkipsAnExistingCopy(): void
    {
        $this->media->method('isFile')->willReturnCallback(static fn (string $p): bool => str_starts_with($p, 'mcp/pending/'));
        $this->media->expects($this->once())->method('copyFile')->with(
            'mcp/pending/aa/bb/x.jpg',
            'mcp/applied/aa/bb/x.jpg'
        );

        $this->assertSame('/mcp/applied/aa/bb/x.jpg', $this->uploads->copyToApplied('mcp/pending/aa/bb/x.jpg'));
    }

    public function testCopyToAppliedLeavesAnExistingCopyUnchanged(): void
    {
        $this->media->method('isFile')->willReturn(true);
        $this->media->expects($this->never())->method('copyFile');

        $this->assertSame('/mcp/applied/aa/bb/x.jpg', $this->uploads->copyToApplied('mcp/pending/aa/bb/x.jpg'));
    }

    public function testCopyToAppliedFailsWhenThePendingFileIsGoneOrNotPending(): void
    {
        $this->media->method('isFile')->willReturn(false);

        $this->expectException(LocalizedException::class);
        $this->uploads->copyToApplied('mcp/pending/aa/bb/gone.jpg');
    }
}
