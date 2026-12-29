<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\Upload;

use Magebit\Mcp\Model\Upload\ImageUploads;
use Magebit\Mcp\Model\Upload\PendingUploads;
use Magebit\Mcp\Model\Upload\UploadConfig;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\TestCase;

class ImageUploadsTest extends TestCase
{
    /**
     * @param array<string, mixed>|null $pending
     */
    private function uploads(?array $pending, int $now): ImageUploads
    {
        $pendingUploads = $this->createMock(PendingUploads::class);
        $pendingUploads->method('find')->with('up-1', 7)->willReturn($pending);
        $config = $this->createConfiguredMock(UploadConfig::class, ['getLinkLifetimeSeconds' => 1800]);
        $dateTime = $this->createConfiguredMock(DateTime::class, ['gmtTimestamp' => $now]);

        return new ImageUploads($pendingUploads, $config, $dateTime);
    }

    public function testFindReturnsNothingForAnUnknownUploadOrAnotherUsersUpload(): void
    {
        $this->assertNull($this->uploads(null, 1000)->find('up-1', 7));
    }

    public function testAnUploadIsUsableOnlyWhileYoungerThanTheLinkLifetime(): void
    {
        $pending = ['path' => 'mcp/pending/aa/bb/x.png', 'format' => 'png', 'modified_at' => 1000, 'size' => 42];

        $young = $this->uploads($pending, 1000 + 1799)->find('up-1', 7);
        $old = $this->uploads($pending, 1000 + 1800)->find('up-1', 7);

        $this->assertSame(
            ['path' => 'mcp/pending/aa/bb/x.png', 'format' => 'png', 'size' => 42, 'uploaded_at' => 1000, 'usable' => true],
            $young
        );
        $this->assertFalse($old['usable'] ?? null);
    }
}
