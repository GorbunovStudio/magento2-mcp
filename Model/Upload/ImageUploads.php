<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Upload;

use Magebit\Mcp\Api\ImageUploadsInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;

class ImageUploads implements ImageUploadsInterface
{
    /**
     * @param PendingUploads $pendingUploads
     * @param UploadConfig $config
     * @param DateTime $dateTime
     */
    public function __construct(
        private readonly PendingUploads $pendingUploads,
        private readonly UploadConfig $config,
        private readonly DateTime $dateTime
    ) {
    }

    /**
     * @inheritDoc
     */
    public function find(string $uploadId, int $adminUserId): ?array
    {
        $pending = $this->pendingUploads->find($uploadId, $adminUserId);
        if ($pending === null) {
            return null;
        }

        return [
            'path' => $pending['path'],
            'format' => $pending['format'],
            'size' => $pending['size'],
            'uploaded_at' => $pending['modified_at'],
            'usable' => $pending['modified_at'] + $this->config->getLinkLifetimeSeconds()
                > $this->dateTime->gmtTimestamp(),
        ];
    }

    /**
     * @inheritDoc
     */
    public function copyToApplied(string $pendingPath): string
    {
        return $this->pendingUploads->copyToApplied($pendingPath);
    }
}
