<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Ui\Component\Listing\Column;

use Magebit\Mcp\Model\OAuth\RefreshTokenRepository;
use Magento\Framework\Escaper;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;

/**
 * Derives token state (active / revoked / expired) and renders it as a stock
 * `.grid-severity-*` badge.
 */
class TokenStatus extends Column
{
    /**
     * @param ContextInterface $context
     * @param UiComponentFactory $uiComponentFactory
     * @param Escaper $escaper
     * @param DateTime $dateTime
     * @param RefreshTokenRepository $refreshTokens
     * @param array<string, mixed> $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly Escaper $escaper,
        private readonly DateTime $dateTime,
        private readonly RefreshTokenRepository $refreshTokens,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * @param array{data?: array{items?: array<int, array<string, mixed>>}} $dataSource
     * @return array<string, mixed>
     */
    public function prepareDataSource(array $dataSource): array
    {
        if (!isset($dataSource['data']['items']) || $dataSource['data']['items'] === []) {
            return $dataSource;
        }

        $now = $this->dateTime->gmtTimestamp();
        $name = $this->getName();

        $renewable = $this->renewableIds($dataSource['data']['items'], $now);
        foreach ($dataSource['data']['items'] as &$item) {
            $id = $item['id'] ?? null;
            [$severity, $label] = $this->classify($item, $now, is_scalar($id) && isset($renewable[(int) $id]));
            // This column replaces `revoked_at` with its badge; the row actions read the flag instead. An ended
            // connection is revoked, or expired with nothing left to renew it.
            $item['is_ended'] = $severity !== 'notice';
            $item[$name] = sprintf(
                '<span class="grid-severity-%s"><span>%s</span></span>',
                $this->escaper->escapeHtmlAttr($severity),
                HtmlEscape::toString($this->escaper->escapeHtml($label))
            );
        }
        unset($item);

        return $dataSource;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @param int $now
     * @return array<int, true> IDs of expired, unrevoked rows that a refresh token can still renew.
     */
    private function renewableIds(array $items, int $now): array
    {
        $expired = [];
        foreach ($items as $item) {
            $id = $item['id'] ?? null;
            if (is_scalar($id) && $this->classify($item, $now, false)[0] === 'minor') {
                $expired[] = (int) $id;
            }
        }

        return array_fill_keys($this->refreshTokens->getRenewableAccessTokenIds($expired), true);
    }

    /**
     * @param array<string, mixed> $item
     * @param int $now
     * @param bool $renewable An expired bearer that a refresh token can renew is still a working connection.
     * @return array{0: string, 1: string}
     */
    private function classify(array $item, int $now, bool $renewable): array
    {
        $revokedAt = $item['revoked_at'] ?? null;
        if (is_string($revokedAt) && $revokedAt !== '') {
            return ['critical', 'Revoked'];
        }

        $expiresAt = $item['expires_at'] ?? null;
        if (is_string($expiresAt) && $expiresAt !== '') {
            $ts = strtotime($expiresAt . ' UTC');
            if ($ts !== false && $ts <= $now && !$renewable) {
                return ['minor', 'Expired'];
            }
        }

        return ['notice', 'Active'];
    }
}
