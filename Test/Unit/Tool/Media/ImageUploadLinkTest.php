<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Tool\Media;

use Magebit\Mcp\Api\ContextualAclAwareInterface;
use Magebit\Mcp\Api\Data\TokenInterface;
use Magebit\Mcp\Api\ToolResultInterface;
use Magebit\Mcp\Model\Auth\AuthenticatedContext;
use Magebit\Mcp\Model\Auth\AuthenticatedContextProvider;
use Magebit\Mcp\Model\Tool\WriteMode;
use Magebit\Mcp\Model\Upload\UploadConfig;
use Magebit\Mcp\Model\Upload\UploadToken;
use Magebit\Mcp\Model\Url\PublicUrlBuilder;
use Magebit\Mcp\Tool\Media\ImageUploadLink;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\DataObject\IdentityGeneratorInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\User\Model\User;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ImageUploadLinkTest extends TestCase
{
    private function tool(): ImageUploadLink
    {
        $deploymentConfig = $this->createMock(DeploymentConfig::class);
        $deploymentConfig->method('get')->willReturn('key');
        $provider = new AuthenticatedContextProvider();
        $provider->set(new AuthenticatedContext(
            $this->createStub(TokenInterface::class),
            $this->createConfiguredMock(User::class, ['getId' => 7])
        ));
        $url = $this->createMock(PublicUrlBuilder::class);
        $url->method('buildUrl')->with('mcp/upload/image')->willReturn('https://shop.example/mcp/upload/image');
        $ids = $this->createMock(IdentityGeneratorInterface::class);
        $ids->method('generateId')->willReturnOnConsecutiveCalls('u1', 'u2');
        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn(1000);
        $dateTime->method('gmtDate')->willReturn('1970-01-01 00:46:40');
        $config = $this->createConfiguredMock(UploadConfig::class, ['getLinkLifetimeSeconds' => 1800]);

        return new ImageUploadLink($provider, new UploadToken($deploymentConfig), $config, $url, $ids, $dateTime);
    }

    public function testItIsAWriteWithItsOwnResourceOnly(): void
    {
        $tool = $this->tool();

        $this->assertSame(WriteMode::WRITE, $tool->getWriteMode());
        $this->assertSame('Magebit_Mcp::tool_media_image_upload_link', $tool->getAclResource());
        $this->assertNotInstanceOf(ContextualAclAwareInterface::class, $tool);
    }

    public function testEachUploadGetsAnIdAnExpiryAndACommandWithoutClientText(): void
    {
        $tool = $this->tool();

        /** @var array{properties: array{uploads: array{maxItems: int, items: array{properties: array{format: array{enum: list<string>}}}}}} $schema */
        $schema = $tool->getInputSchema();
        $this->assertSame(['jpeg', 'png'], $schema['properties']['uploads']['items']['properties']['format']['enum']);
        $this->assertSame(10, $schema['properties']['uploads']['maxItems']);
        $result = $tool->execute(['uploads' => [['format' => 'jpeg'], ['format' => 'png']]]);
        /** @var array{uploads: list<array<string, string>>} $decoded */
        $decoded = json_decode($this->text($result), true);
        $uploads = $decoded['uploads'];

        $this->assertSame(['u1', 'u2'], array_column($uploads, 'upload_id'));
        $this->assertSame(['1970-01-01 00:46:40', '1970-01-01 00:46:40'], array_column($uploads, 'expires_at'));
        $this->assertSame(
            ['https://shop.example/mcp/upload/image', 'https://shop.example/mcp/upload/image'],
            array_column($uploads, 'upload_url')
        );
        $this->assertMatchesRegularExpression(
            '#^curl -sS --globoff -T "\$FILE" -H \'Authorization: Bearer [A-Za-z0-9_.-]+\' '
            . '\'https://shop\.example/mcp/upload/image\'$#',
            $uploads[0]['command']
        );
    }

    public function testTheAuditSummaryHasTheCountAndIdsButNoToken(): void
    {
        $result = $this->tool()->execute(['uploads' => [[], []]]);

        $this->assertSame(['upload_count' => 2, 'upload_ids' => ['u1', 'u2']], $result->getAuditSummary());
    }

    public function testElevenUploadsAreRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->tool()->execute(['uploads' => array_fill(0, 11, [])]);
    }

    public function testTheDescriptionNamesNoLimitAndNoModule(): void
    {
        $description = $this->tool()->getDescription();

        $this->assertDoesNotMatchRegularExpression('/custom|\d+\s?(MB|px)/i', $description);
    }

    private function text(ToolResultInterface $result): string
    {
        $content = $result->getContent();

        $text = $content[0]['text'] ?? '';

        return is_string($text) ? $text : '';
    }
}
