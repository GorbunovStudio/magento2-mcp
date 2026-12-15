<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Ui\Component\Listing\Column;

use Magebit\Mcp\Model\Adminhtml\ConnectionOwnerGuard;
use Magebit\Mcp\Ui\Component\Listing\Column\TokenActions;
use Magento\Framework\Escaper;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponent\Processor;
use Magento\Framework\View\Element\UiComponentFactory;
use PHPUnit\Framework\TestCase;

/**
 * Delete is offered only to users who hold the MCP Connections permission; Revoke only for an active row.
 */
class TokenActionsTest extends TestCase
{
    public function testUserWithTheConnectionsPermissionGetsRevokeAndDelete(): void
    {
        self::assertSame(['revoke', 'delete'], array_keys($this->actions(null, null)));
    }

    public function testOwnOnlyUserGetsRevokeWithoutDelete(): void
    {
        self::assertSame(['revoke'], array_keys($this->actions(5, null)));
    }

    public function testARevokedRowOfAnOwnOnlyUserHasNoActions(): void
    {
        self::assertSame([], $this->actions(5, '2026-12-15 10:00:00'));
    }

    public function testRevokeIsOfferedForAnActiveRowWhoseStatusBadgeReplacedRevokedAt(): void
    {
        $badge = '<span class="grid-severity-notice"><span>Active</span></span>';

        self::assertSame(['revoke'], array_keys($this->actions(5, $badge, false)));
    }

    public function testNoRevokeForARevokedRowWhoseStatusBadgeReplacedRevokedAt(): void
    {
        $badge = '<span class="grid-severity-critical"><span>Revoked</span></span>';

        self::assertSame([], $this->actions(5, $badge, true));
    }

    /**
     * @param int|null $ownOnlyUserId
     * @param string|null $revokedAt
     * @param bool|null $isRevoked Set by the status column when it ran first.
     * @return array<string, mixed>
     */
    private function actions(?int $ownOnlyUserId, ?string $revokedAt, ?bool $isRevoked = null): array
    {
        $context = $this->createMock(ContextInterface::class);
        $context->method('getProcessor')->willReturn($this->createMock(Processor::class));
        $escaper = $this->createMock(Escaper::class);
        $escaper->method('escapeHtml')->willReturnArgument(0);
        $urls = $this->createMock(UrlInterface::class);
        $urls->method('getUrl')->willReturn('https://example.com/admin/x');
        $guard = $this->createMock(ConnectionOwnerGuard::class);
        $guard->method('ownOnlyUserId')->willReturn($ownOnlyUserId);

        $column = new TokenActions(
            $context,
            $this->createMock(UiComponentFactory::class),
            $urls,
            $escaper,
            $guard,
            [],
            ['name' => 'actions']
        );
        $row = ['id' => 7, 'name' => 'Claude', 'revoked_at' => $revokedAt];
        if ($isRevoked !== null) {
            $row['is_revoked'] = $isRevoked;
        }
        /** @var array{data: array{items: array<int, array<string, mixed>>}} $result */
        $result = $column->prepareDataSource(['data' => ['items' => [$row]]]);
        $cell = $result['data']['items'][0]['actions'] ?? null;
        self::assertIsArray($cell);
        /** @var array<string, mixed> $cell */
        return $cell;
    }
}
