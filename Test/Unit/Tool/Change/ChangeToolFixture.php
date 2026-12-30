<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Tool\Change;

use Magebit\Mcp\Api\Data\PreparedChange;
use Magebit\Mcp\Model\Tool\Schema\Builder\ObjectBuilder;
use Magebit\Mcp\Model\Tool\Schema\Builder\StringBuilder;
use Magebit\Mcp\Model\Tool\Schema\Schema;
use Magebit\Mcp\Tool\Change\AbstractChangeTool;

/**
 * A change tool as a module writes it.
 */
class ChangeToolFixture extends AbstractChangeTool
{
    public int $prepared = 0;

    /**
     * @inheritDoc
     */
    public function getName(): string
    {
        return 'order.update_email';
    }

    /**
     * @inheritDoc
     */
    public function getTitle(): string
    {
        return 'Change Email';
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return 'Changes the email of an order.';
    }

    /**
     * @inheritDoc
     */
    public function getAclResource(): string
    {
        return 'Mod::order_update_email';
    }

    /**
     * @inheritDoc
     */
    protected function getArgumentsSchema(): ObjectBuilder
    {
        return Schema::object()
            ->string('order_number', fn (StringBuilder $s) => $s->required())
            ->string('email', fn (StringBuilder $s) => $s->required());
    }

    /**
     * @inheritDoc
     */
    public function prepare(array $arguments): PreparedChange
    {
        $this->prepared++;

        return $arguments['email'] === 'bad'
            ? PreparedChange::invalid('Enter a valid email.')
            : new PreparedChange('order_email', 42, ['email' => $arguments['email']]);
    }
}
