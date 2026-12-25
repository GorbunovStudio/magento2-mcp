<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Tool\Media;

use Magebit\Mcp\Api\ToolInterface;
use Magebit\Mcp\Api\ToolResultInterface;
use Magebit\Mcp\Model\Auth\AuthenticatedContextProvider;
use Magebit\Mcp\Model\Tool\Schema\Builder\ArrayBuilder;
use Magebit\Mcp\Model\Tool\Schema\Builder\ObjectBuilder;
use Magebit\Mcp\Model\Tool\Schema\Builder\StringBuilder;
use Magebit\Mcp\Model\Tool\Schema\Schema;
use Magebit\Mcp\Model\Tool\ToolResult;
use Magebit\Mcp\Model\Tool\WriteMode;
use Magebit\Mcp\Model\Upload\UploadConfig;
use Magebit\Mcp\Model\Upload\UploadToken;
use Magebit\Mcp\Model\Url\PublicUrlBuilder;
use Magento\Framework\DataObject\IdentityGeneratorInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use RuntimeException;

/**
 * MCP tool `media_image_upload_link`: issues single-use upload links. A link lets the client write one image file into
 * media outside MCP, so the image bytes never pass through the model; the upload changes nothing until a module's
 * change preview uses it and it is applied. It counts as a write.
 */
class ImageUploadLink implements ToolInterface
{
    public const TOOL_NAME = 'media.image.upload_link';
    public const ACL_RESOURCE = 'Magebit_Mcp::tool_media_image_upload_link';
    private const UPLOAD_PATH = 'mcp/upload/image';
    private const MAX_UPLOADS = 10;

    /**
     * @param AuthenticatedContextProvider $contextProvider
     * @param UploadToken $token
     * @param UploadConfig $config
     * @param PublicUrlBuilder $urlBuilder
     * @param IdentityGeneratorInterface $idGenerator
     * @param DateTime $dateTime
     */
    public function __construct(
        private readonly AuthenticatedContextProvider $contextProvider,
        private readonly UploadToken $token,
        private readonly UploadConfig $config,
        private readonly PublicUrlBuilder $urlBuilder,
        private readonly IdentityGeneratorInterface $idGenerator,
        private readonly DateTime $dateTime
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getName(): string
    {
        return self::TOOL_NAME;
    }

    /**
     * @inheritDoc
     */
    public function getTitle(): string
    {
        return 'Get Image Upload Links';
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return 'Get one single-use upload link for each image to upload, 1 to 10. For each, run its `command` in a '
            . 'shell after setting the shell variable FILE to the local image path, for example '
            . '`FILE=/path/to/photo.jpg; curl ...`; the image bytes do not pass through you. The JSON answer '
            . 'gives the stored format and size, or the refusal with the limit that applies. Pass the `upload_id` to '
            . 'the preview tool of the change that uses the image. An upload changes nothing until it is used in a '
            . 'preview and applied, and it must be used before its link expires (`expires_at`).';
    }

    /**
     * @inheritDoc
     */
    public function getInputSchema(): array
    {
        return Schema::object()
            ->array('uploads', fn (ArrayBuilder $a) => $a
                ->ofObjects(fn (ObjectBuilder $o) => $o
                    ->string('format', fn (StringBuilder $s) => $s->enum(['jpeg', 'png'])
                        ->description('Force the stored format; by default JPEG, or PNG for transparency.')))
                ->minItems(1)
                ->maxItems(self::MAX_UPLOADS)
                ->description('One entry for each image.')
                ->required())
            ->toArray();
    }

    /**
     * @inheritDoc
     */
    public function getAclResource(): string
    {
        return self::ACL_RESOURCE;
    }

    /**
     * @inheritDoc
     */
    public function getWriteMode(): WriteMode
    {
        return WriteMode::WRITE;
    }

    /**
     * @inheritDoc
     */
    public function getConfirmationRequired(): bool
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    public function execute(array $arguments): ToolResultInterface
    {
        $uploads = $arguments['uploads'] ?? null;
        if (!is_array($uploads) || $uploads === [] || count($uploads) > self::MAX_UPLOADS) {
            throw new RuntimeException('Give 1 to 10 uploads.');
        }
        $userId = $this->contextProvider->get()->getAdminUserId();
        $expiresAt = $this->dateTime->gmtTimestamp() + $this->config->getLinkLifetimeSeconds();
        $url = $this->urlBuilder->buildUrl(self::UPLOAD_PATH);
        $expiresAtText = $this->dateTime->gmtDate('Y-m-d H:i:s', $expiresAt);

        $links = [];
        foreach ($uploads as $upload) {
            $format = is_array($upload) && is_string($upload['format'] ?? null) ? $upload['format'] : null;
            $format = $format === 'jpeg' ? 'jpg' : $format;
            $uploadId = $this->idGenerator->generateId();
            $token = $this->token->issue($uploadId, $userId, $format, $expiresAt);
            $links[] = [
                'upload_id' => $uploadId,
                'upload_url' => $url,
                'expires_at' => $expiresAtText,
                'command' => sprintf(
                    "curl -sS --globoff -T \"\$FILE\" -H 'Authorization: Bearer %s' '%s'",
                    $token,
                    $url
                ),
            ];
        }
        $json = json_encode(['expires_at' => $expiresAtText, 'uploads' => $links], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new RuntimeException('Failed to encode the upload links as JSON.');
        }

        return ToolResult::text(
            $json,
            ['upload_count' => count($links), 'upload_ids' => array_column($links, 'upload_id')]
        );
    }
}
