<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Adminhtml;

use Magebit\Mcp\Model\OAuth\RefreshTokenRepository;
use Magebit\Mcp\Model\Token;

/**
 * Whether a connection can still work. A bearer past its expiry is refused, but an OAuth connection renews it with a
 * refresh token that outlives it; such a connection is still working, and a revoke ends it. A revoked connection, and
 * an expired bearer without a usable refresh token, are already ended.
 */
class ConnectionStatus
{
    /**
     * @param RefreshTokenRepository $refreshTokens
     */
    public function __construct(
        private readonly RefreshTokenRepository $refreshTokens
    ) {
    }

    /**
     * @param Token $token
     * @return bool
     */
    public function isEnded(Token $token): bool
    {
        if ($token->isRevoked()) {
            return true;
        }
        if (!$token->isExpired()) {
            return false;
        }
        $id = $token->getId();

        return $id === null || $this->refreshTokens->getRenewableAccessTokenIds([$id]) === [];
    }
}
