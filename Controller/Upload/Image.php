<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Controller\Upload;

use Magebit\Mcp\Exception\UploadRefusedException;
use Magebit\Mcp\Model\Upload\ImageProcessor;
use Magebit\Mcp\Model\Upload\PendingUploads;
use Magebit\Mcp\Model\Upload\UploadConfig;
use Magebit\Mcp\Model\Upload\UploadToken;
use Magento\Framework\App\Action\HttpPutActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;

/**
 * `PUT /mcp/upload/image`: stores one processed image for the Admin user of a valid, unused upload link. The token in
 * the `Authorization: Bearer` header is the authorization; the upload changes no store data until a module's change
 * uses it and it is applied.
 */
class Image implements HttpPutActionInterface, CsrfAwareActionInterface
{
    private const LOCK_TIMEOUT_SECONDS = 5;

    /**
     * @param HttpRequest $request
     * @param HttpResponse $response
     * @param UploadToken $token
     * @param UploadConfig $config
     * @param ImageProcessor $processor
     * @param PendingUploads $pendingUploads
     * @param LockManagerInterface $lockManager
     * @param DateTime $dateTime
     */
    public function __construct(
        private readonly HttpRequest $request,
        private readonly HttpResponse $response,
        private readonly UploadToken $token,
        private readonly UploadConfig $config,
        private readonly ImageProcessor $processor,
        private readonly PendingUploads $pendingUploads,
        private readonly LockManagerInterface $lockManager,
        private readonly DateTime $dateTime
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(): ResponseInterface
    {
        try {
            return $this->answer(200, $this->store());
        } catch (UploadRefusedException $e) {
            return $this->answer($e->getCode(), ['error' => $e->getMessage()]);
        }
    }

    /**
     * @inheritDoc
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * @inheritDoc
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     * @throws UploadRefusedException
     */
    private function store(): array
    {
        $header = (string) $this->request->getHeader('Authorization');
        $claims = str_starts_with($header, 'Bearer ') ? $this->token->verify(substr($header, 7)) : null;
        if ($claims === null || $claims['expires_at'] < $this->dateTime->gmtTimestamp()) {
            throw new UploadRefusedException('The upload link is invalid or expired.', 401);
        }

        $maxBytes = $this->config->getMaxBytes();
        $tooLarge = sprintf('The file is over %d MB.', intdiv($maxBytes, 1024 * 1024));
        $length = $this->request->getServer('CONTENT_LENGTH');
        if (!is_scalar($length) || (int) $length <= 0) {
            throw new UploadRefusedException('Send the file with a Content-Length.', 411);
        }
        if ((int) $length > $maxBytes) {
            throw new UploadRefusedException($tooLarge, 413);
        }
        $body = $this->request->getContent();
        if (!is_string($body) || strlen($body) > $maxBytes) {
            throw new UploadRefusedException($tooLarge, 413);
        }

        $lockName = 'magebit_mcp_upload_' . $claims['upload_id'];
        if (!$this->lockManager->lock($lockName, self::LOCK_TIMEOUT_SECONDS)) {
            throw new UploadRefusedException('The upload link is in use.', 409);
        }
        try {
            if ($this->pendingUploads->find($claims['upload_id'], $claims['user_id']) !== null) {
                throw new UploadRefusedException('The upload link was used already.', 409);
            }
            $image = $this->processor->process($body, $claims['format']);
            $this->pendingUploads->write($claims['upload_id'], $claims['user_id'], $image['data'], $image['format']);
        } finally {
            $this->lockManager->unlock($lockName);
        }
        $this->pendingUploads->cleanup($this->dateTime->gmtTimestamp());

        return [
            'upload_id' => $claims['upload_id'],
            'format' => $image['format'],
            'width' => $image['width'],
            'height' => $image['height'],
            'size' => strlen($image['data']),
        ];
    }

    /**
     * @param int $status
     * @param array<string, mixed> $body
     * @return ResponseInterface
     */
    private function answer(int $status, array $body): ResponseInterface
    {
        $json = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->response->setHttpResponseCode($status);
        $this->response->setHeader('Content-Type', 'application/json', true);
        $this->response->setHeader('Cache-Control', 'no-store', true);
        $this->response->setBody($json);

        return $this->response;
    }
}
