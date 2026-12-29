<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Upload;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Config\ConfigOptionsListConstants;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use RuntimeException;

/**
 * Processed uploads wait under `pub/media/mcp/pending/` until a module's change uses them. No table is kept: the name
 * of a file is an HMAC of the upload ID and the Admin user ID, so another user's upload ID finds nothing, and a file
 * for the name means that the link is used.
 *
 * @phpstan-type Pending array{path: string, format: string, modified_at: int, size: int}
 */
class PendingUploads
{
    /** The highest upload link lifetime plus the highest pending change lifetime, in minutes. */
    public const RETENTION_MINUTES = 180;

    private const PENDING_DIRECTORY = 'mcp/pending';
    private const APPLIED_DIRECTORY = 'mcp/applied';
    private const EXTENSIONS = ['jpg', 'png'];

    private WriteInterface $media;

    /**
     * @param Filesystem $filesystem
     * @param DeploymentConfig $deploymentConfig
     */
    public function __construct(
        Filesystem $filesystem,
        private readonly DeploymentConfig $deploymentConfig
    ) {
        $this->media = $filesystem->getDirectoryWrite(DirectoryList::MEDIA);
    }

    /**
     * @param string $uploadId
     * @param int $userId
     * @return array<string, mixed>|null
     * @phpstan-return Pending|null
     */
    public function find(string $uploadId, int $userId): ?array
    {
        foreach (self::EXTENSIONS as $extension) {
            $path = $this->path($uploadId, $userId, $extension);
            if ($this->media->isFile($path)) {
                $stat = $this->media->stat($path);

                return [
                    'path' => $path,
                    'format' => $extension,
                    'modified_at' => (int) $stat['mtime'],
                    'size' => (int) $stat['size'],
                ];
            }
        }

        return null;
    }

    /**
     * @param string $uploadId
     * @param int $userId
     * @param string $data
     * @param string $extension
     * @return string The path of the file, relative to the media directory.
     */
    public function write(string $uploadId, int $userId, string $data, string $extension): string
    {
        $path = $this->path($uploadId, $userId, $extension);
        $this->media->writeFile($path, $data);

        return $path;
    }

    /**
     * Deletes the pending files that no link and no pending change can still use, whatever the settings are now.
     *
     * @param int $now
     * @return void
     */
    public function cleanup(int $now): void
    {
        $limit = $now - self::RETENTION_MINUTES * 60;
        if (!$this->media->isDirectory(self::PENDING_DIRECTORY)) {
            return;
        }
        foreach ($this->media->search('*/*/*', self::PENDING_DIRECTORY) as $path) {
            if ($this->media->isFile($path) && (int) $this->media->stat($path)['mtime'] < $limit) {
                $this->media->delete($path);
            }
        }
    }

    /**
     * Copies a pending file to `mcp/applied/` unless its copy exists.
     *
     * @param string $pendingPath
     * @return string The media-relative path of the copy, with a leading slash.
     * @throws LocalizedException
     */
    public function copyToApplied(string $pendingPath): string
    {
        if (!$this->media->isFile($pendingPath)) {
            throw new LocalizedException(__('The uploaded file is gone; upload and preview again.'));
        }
        $target = self::APPLIED_DIRECTORY . substr($pendingPath, strlen(self::PENDING_DIRECTORY));
        if (!$this->media->isFile($target)) {
            $this->media->copyFile($pendingPath, $target);
        }

        return '/' . $target;
    }

    /**
     * @param string $uploadId
     * @param int $userId
     * @param string $extension
     * @return string
     */
    private function path(string $uploadId, int $userId, string $extension): string
    {
        $key = $this->deploymentConfig->get(ConfigOptionsListConstants::CONFIG_PATH_CRYPT_KEY);
        if (!is_string($key) || $key === '') {
            throw new RuntimeException('The deployment has no crypt key.');
        }
        $name = substr(hash_hmac('sha256', $uploadId . '|' . $userId, $key), 0, 40);

        return sprintf(
            '%s/%s/%s/%s.%s',
            self::PENDING_DIRECTORY,
            substr($name, 0, 2),
            substr($name, 2, 2),
            $name,
            $extension
        );
    }
}
