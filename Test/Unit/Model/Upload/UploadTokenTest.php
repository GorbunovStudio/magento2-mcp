<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\Upload;

use Magebit\Mcp\Model\Upload\UploadToken;
use Magento\Framework\App\DeploymentConfig;
use PHPUnit\Framework\TestCase;

class UploadTokenTest extends TestCase
{
    private function token(string $key = 'secret-key'): UploadToken
    {
        $config = $this->createMock(DeploymentConfig::class);
        $config->method('get')->with('crypt/key')->willReturn($key);

        return new UploadToken($config);
    }

    public function testTheClaimsComeBackFromAValidToken(): void
    {
        $token = $this->token()->issue('up-1', 7, 'png', 2000000000);

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $token);
        $this->assertSame(
            ['upload_id' => 'up-1', 'user_id' => 7, 'format' => 'png', 'expires_at' => 2000000000],
            $this->token()->verify($token)
        );
    }

    public function testATamperedTokenOrAnotherKeyIsNotAccepted(): void
    {
        $token = $this->token()->issue('up-1', 7, null, 2000000000);
        [$body, $signature] = explode('.', $token);
        $forged = rtrim(strtr(base64_encode((string) json_encode(
            ['upload_id' => 'up-1', 'user_id' => 1, 'format' => null, 'expires_at' => 2000000000]
        )), '+/', '-_'), '=');

        $this->assertNull($this->token()->verify($forged . '.' . $signature));
        $this->assertNull($this->token()->verify($body . '.x' . $signature));
        $this->assertNull($this->token('other-key')->verify($token));
        $this->assertNull($this->token()->verify('not a token'));
    }
}
