<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Auth;

/**
 * How the user of a connection approves changes: with the button of the page in the chat, or by answering the
 * assistant. A person chooses it when the connection is created; the server never switches it.
 */
enum ApprovalMethod: string
{
    case PAGE = 'page';
    case CHAT = 'chat';

    /**
     * @param mixed $value Stored or submitted value; anything but a known method is the page.
     * @return self
     */
    // phpcs:ignore Magento2.Functions.StaticFunction
    public static function fromValue(mixed $value): self
    {
        return (is_string($value) ? self::tryFrom($value) : null) ?? self::PAGE;
    }
}
