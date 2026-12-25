<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Upload;

use JsonException;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Config\ConfigOptionsListConstants;
use RuntimeException;

/**
 * The token of an upload link: base64url JSON with the upload ID, the Admin user, the requested format and the expiry,
 * signed with HMAC-SHA256 keyed with the deployment's crypt key. It authorizes one upload and nothing else.
 *
 * @phpstan-type Claims array{upload_id: string, user_id: int, format: string|null, expires_at: int}
 */
class UploadToken
{
    /**
     * @param DeploymentConfig $deploymentConfig
     */
    public function __construct(private readonly DeploymentConfig $deploymentConfig)
    {
    }

    /**
     * @param string $uploadId
     * @param int $userId
     * @param string|null $format
     * @param int $expiresAt
     * @return string
     */
    public function issue(string $uploadId, int $userId, ?string $format, int $expiresAt): string
    {
        $claims = json_encode(
            ['upload_id' => $uploadId, 'user_id' => $userId, 'format' => $format, 'expires_at' => $expiresAt],
            JSON_THROW_ON_ERROR
        );
        $body = $this->encode($claims);

        return $body . '.' . $this->encode($this->sign($body));
    }

    /**
     * @param string $token
     * @return array<string, mixed>|null The claims of a token with a valid signature, expired or not.
     * @phpstan-return Claims|null
     */
    public function verify(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2 || !hash_equals($this->sign($parts[0]), (string) $this->decode($parts[1]))) {
            return null;
        }
        try {
            $claims = json_decode((string) $this->decode($parts[0]), true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (
            !is_array($claims) || !is_string($claims['upload_id'] ?? null) || !is_int($claims['user_id'] ?? null)
            || !is_int($claims['expires_at'] ?? null)
            || !(is_string($claims['format'] ?? null) || ($claims['format'] ?? null) === null)
        ) {
            return null;
        }

        return [
            'upload_id' => $claims['upload_id'],
            'user_id' => $claims['user_id'],
            'format' => $claims['format'],
            'expires_at' => $claims['expires_at'],
        ];
    }

    /**
     * @param string $body
     * @return string
     */
    private function sign(string $body): string
    {
        $key = $this->deploymentConfig->get(ConfigOptionsListConstants::CONFIG_PATH_CRYPT_KEY);
        if (!is_string($key) || $key === '') {
            throw new RuntimeException('The deployment has no crypt key.');
        }

        return hash_hmac('sha256', $body, $key, true);
    }

    /**
     * @param string $data
     * @return string
     */
    private function encode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * @param string $data
     * @return string|false
     */
    private function decode(string $data): string|false
    {
        return base64_decode(strtr($data, '-_', '+/'), true);
    }
}
