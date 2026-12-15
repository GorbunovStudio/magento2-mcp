<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Ui\Component\Listing\Column;

use Magebit\Mcp\Model\OAuth\RefreshTokenRepository;
use Magebit\Mcp\Ui\Component\Listing\Column\TokenStatus;
use Magento\Framework\Escaper;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponent\Processor;
use Magento\Framework\View\Element\UiComponentFactory;
use PHPUnit\Framework\TestCase;

/**
 * The status badge replaces `revoked_at`, so it leaves the revoked flag for the row actions.
 */
class TokenStatusTest extends TestCase
{
    public function testActiveRowIsNotFlaggedRevoked(): void
    {
        $item = $this->render(['revoked_at' => null, 'expires_at' => '2099-01-01 00:00:00']);

        self::assertFalse($item['is_ended']);
        self::assertIsString($item['revoked_at']);
        self::assertStringContainsString('Active', $item['revoked_at']);
    }

    public function testRevokedRowIsFlaggedRevoked(): void
    {
        $item = $this->render(['revoked_at' => '2026-12-15 10:00:00', 'expires_at' => '2099-01-01 00:00:00']);

        self::assertTrue($item['is_ended']);
        self::assertIsString($item['revoked_at']);
        self::assertStringContainsString('Revoked', $item['revoked_at']);
    }

    public function testExpiredRowWithNothingToRenewItIsEnded(): void
    {
        $item = $this->render(['id' => 3, 'revoked_at' => null, 'expires_at' => '2000-01-01 00:00:00']);

        self::assertTrue($item['is_ended']);
        self::assertIsString($item['revoked_at']);
        self::assertStringContainsString('Expired', $item['revoked_at']);
    }

    public function testExpiredBearerThatARefreshTokenCanRenewStaysActive(): void
    {
        $item = $this->render(['id' => 3, 'revoked_at' => null, 'expires_at' => '2000-01-01 00:00:00'], [3]);

        self::assertFalse($item['is_ended']);
        self::assertIsString($item['revoked_at']);
        self::assertStringContainsString('Active', $item['revoked_at']);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, int> $renewable Access token IDs a refresh token can renew.
     * @return array<string, mixed>
     */
    private function render(array $row, array $renewable = []): array
    {
        $context = $this->createMock(ContextInterface::class);
        $context->method('getProcessor')->willReturn($this->createMock(Processor::class));
        $escaper = $this->createMock(Escaper::class);
        $escaper->method('escapeHtml')->willReturnArgument(0);
        $escaper->method('escapeHtmlAttr')->willReturnArgument(0);
        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn(strtotime('2026-12-15 12:00:00 UTC'));

        $refreshTokens = $this->createMock(RefreshTokenRepository::class);
        $refreshTokens->method('getRenewableAccessTokenIds')->willReturnCallback(
            static fn (array $ids): array => array_values(array_intersect($ids, $renewable))
        );

        $column = new TokenStatus(
            $context,
            $this->createMock(UiComponentFactory::class),
            $escaper,
            $dateTime,
            $refreshTokens,
            [],
            ['name' => 'revoked_at']
        );
        /** @var array{data: array{items: array<int, array<string, mixed>>}} $result */
        $result = $column->prepareDataSource(['data' => ['items' => [$row]]]);
        return $result['data']['items'][0];
    }
}
