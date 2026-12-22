<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Api;

use Magento\Framework\Exception\LocalizedException;

/**
 * Lets a module's change preview and handler use images uploaded through `media.image.upload_link`.
 *
 * @api
 */
interface ImageUploadsInterface
{
    /**
     * Finds the pending upload of the Admin user the link was issued to.
     *
     * @param string $uploadId
     * @param int $adminUserId
     * @return array{path: string, format: string, size: int, uploaded_at: int, usable: bool}|null Null for an unknown
     *     upload or another user's. `path` is relative to the media directory, `uploaded_at` is a Unix time and
     *     `usable` says whether the upload is younger than the upload link lifetime.
     */
    public function find(string $uploadId, int $adminUserId): ?array;

    /**
     * Copies a pending file to `pub/media/mcp/applied/` unless its copy exists there, and keeps the pending file.
     *
     * @param string $pendingPath The `path` from `find()`.
     * @return string The media-relative path of the copy, with a leading slash: `/mcp/applied/...`.
     * @throws LocalizedException When the pending file is gone.
     */
    public function copyToApplied(string $pendingPath): string;
}
