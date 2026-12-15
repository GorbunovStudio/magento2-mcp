<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\OAuth;

/**
 * Redirect-URI check per OAuth 2.1 §4.1.3. Comparison is byte-exact, and
 * {@see ClientCredentialIssuer} rejects registered URIs with `?` or `#` so an
 * incoming URI carrying unregistered decorations cannot spuriously match.
 * The one exception is a registered `http://127.0.0.1` or `http://localhost` URI,
 * which accepts any port (RFC 8252 §7.3). Nothing is parsed: the requested URI
 * must equal the registered string with a port put right after the host.
 */
class RedirectUriValidator
{
    private const LOOPBACK_PATTERN = '#^(http://(?:127\.0\.0\.1|localhost))(?::[0-9]*)?((?:/.*)?)$#sD';

    /**
     * @param Client $client
     * @param string $providedUri
     * @return bool
     */
    public function isAllowed(Client $client, string $providedUri): bool
    {
        foreach ($client->getRedirectUris() as $allowed) {
            if (preg_match(self::LOOPBACK_PATTERN, $allowed, $parts) === 1) {
                if ($this->matchesLoopback($parts[1], $parts[2], $providedUri)) {
                    return true;
                }
                continue;
            }
            if (hash_equals($allowed, $providedUri)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string $hostPrefix Scheme and host of the registered URI.
     * @param string $rest Everything after the registered host and optional port.
     * @param string $providedUri
     * @return bool
     */
    private function matchesLoopback(string $hostPrefix, string $rest, string $providedUri): bool
    {
        $pattern = '#^' . preg_quote($hostPrefix, '#') . ':([1-9][0-9]{0,4})' . preg_quote($rest, '#') . '$#D';
        return preg_match($pattern, $providedUri, $match) === 1 && (int) $match[1] <= 65535;
    }
}
