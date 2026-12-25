<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\Upload;

use Magebit\Mcp\Controller\Upload\Image;
use Magebit\Mcp\Exception\UploadRefusedException;
use Magebit\Mcp\Model\Upload\ImageProcessor;
use Magebit\Mcp\Model\Upload\PendingUploads;
use Magebit\Mcp\Model\Upload\UploadConfig;
use Magebit\Mcp\Model\Upload\UploadToken;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ImageControllerTest extends TestCase
{
    private const NOW = 1_000_000;

    private MockObject&HttpRequest $request;
    private MockObject&HttpResponse $response;
    private MockObject&UploadToken $token;
    private MockObject&UploadConfig $config;
    private MockObject&ImageProcessor $processor;
    private MockObject&PendingUploads $pending;
    private Image $controller;
    private int $status = 0;
    private string $body = '';

    protected function setUp(): void
    {
        $this->request = $this->createMock(HttpRequest::class);
        $this->response = $this->createMock(HttpResponse::class);
        $this->response->method('setHttpResponseCode')->willReturnCallback(function (int $code): HttpResponse {
            $this->status = $code;

            return $this->response;
        });
        $this->response->method('setBody')->willReturnCallback(function (string $body): HttpResponse {
            $this->body = $body;

            return $this->response;
        });
        $this->token = $this->createMock(UploadToken::class);
        $this->config = $this->createMock(UploadConfig::class);
        $this->config->method('getMaxBytes')->willReturn(5 * 1024 * 1024);
        $this->processor = $this->createMock(ImageProcessor::class);
        $this->pending = $this->createMock(PendingUploads::class);
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->method('lock')->willReturn(true);
        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn(self::NOW);
        $this->controller = new Image(
            $this->request,
            $this->response,
            $this->token,
            $this->config,
            $this->processor,
            $this->pending,
            $lock,
            $dateTime
        );
    }

    /**
     * @param array<string, mixed>|null $claims
     */
    private function send(?string $authorization, ?array $claims, mixed $length = 10, string $body = '0123456789'): void
    {
        $this->request->method('getHeader')->with('Authorization')->willReturn($authorization ?? false);
        $this->token->method('verify')->willReturn($claims);
        $this->request->method('getServer')->with('CONTENT_LENGTH')->willReturn($length);
        $this->request->method('getContent')->willReturn($body);
        $this->controller->execute();
    }

    /**
     * @return array<string, mixed>
     */
    private function claims(int $expiresAt = self::NOW + 60): array
    {
        return ['upload_id' => 'up-1', 'user_id' => 7, 'format' => null, 'expires_at' => $expiresAt];
    }

    public function testAMissingInvalidOrExpiredTokenIsRefusedWith401(): void
    {
        $this->send(null, null);
        $this->assertSame(401, $this->status);
    }

    public function testAnExpiredLinkIsRefusedWith401(): void
    {
        $this->send('Bearer abc', $this->claims(self::NOW - 1));
        $this->assertSame(401, $this->status);
    }

    public function testAMissingContentLengthIsRefusedWith411(): void
    {
        $this->send('Bearer abc', $this->claims(), null);
        $this->assertSame(411, $this->status);
    }

    public function testABodyOverTheConfiguredMaximumIsRefusedWith413(): void
    {
        $this->send('Bearer abc', $this->claims(), 5 * 1024 * 1024 + 1);
        $this->assertSame(413, $this->status);
        $this->assertSame(['error' => 'The file is over 5 MB.'], json_decode($this->body, true));
    }

    public function testAReusedLinkIsRefusedWith409AndStoresNothing(): void
    {
        $this->pending->method('find')->willReturn(['path' => 'p', 'format' => 'jpg', 'modified_at' => 1, 'size' => 1]);
        $this->pending->expects($this->never())->method('write');

        $this->send('Bearer abc', $this->claims());

        $this->assertSame(409, $this->status);
    }

    public function testANonImageIsRefusedWith422(): void
    {
        $this->pending->method('find')->willReturn(null);
        $this->processor->method('process')->willThrowException(new UploadRefusedException('The file is not a supported image.', 422));
        $this->pending->expects($this->never())->method('write');

        $this->send('Bearer abc', $this->claims());

        $this->assertSame(422, $this->status);
    }

    public function testAnAcceptedUploadIsStoredPendingAndTheCleanupRuns(): void
    {
        $this->pending->method('find')->willReturn(null);
        $this->processor->method('process')->willReturn(['data' => 'abc', 'format' => 'jpg', 'width' => 100, 'height' => 50]);
        $this->pending->expects($this->once())->method('write')->with('up-1', 7, 'abc', 'jpg');
        $this->pending->expects($this->once())->method('cleanup')->with(self::NOW);

        $this->send('Bearer abc', $this->claims());

        $this->assertSame(200, $this->status);
        $this->assertSame(
            ['upload_id' => 'up-1', 'format' => 'jpg', 'width' => 100, 'height' => 50, 'size' => 3],
            json_decode($this->body, true)
        );
    }
}
