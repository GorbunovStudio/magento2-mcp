<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\Prompt;

use Magebit\Mcp\Api\PromptInterface;
use Magebit\Mcp\Api\ToolDependentPromptInterface;
use Magebit\Mcp\Api\ToolRegistryInterface;
use Magebit\Mcp\Model\Prompt\PromptToolsCheck;
use Magebit\Mcp\Model\Tool\DisabledTools;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PromptToolsCheckTest extends TestCase
{
    public function testPromptWithoutTheInterfaceIsServed(): void
    {
        self::assertTrue($this->check([], [])->isServed($this->createMock(PromptInterface::class)));
    }

    public function testServedWhenEveryToolIsRegisteredAndOn(): void
    {
        self::assertTrue($this->check(['a.b', 'c.d'], [])->isServed($this->prompt(['a.b', 'c.d'])));
    }

    public function testNotServedWhenAToolIsTurnedOff(): void
    {
        self::assertFalse($this->check(['a.b', 'c.d'], ['c.d'])->isServed($this->prompt(['a.b', 'c.d'])));
    }

    public function testNotServedWhenAToolIsNotRegistered(): void
    {
        self::assertFalse($this->check(['a.b'], [])->isServed($this->prompt(['a.b', 'c.d'])));
    }

    /**
     * @param list<string> $tools
     */
    private function prompt(array $tools): PromptInterface
    {
        /** @var PromptInterface&ToolDependentPromptInterface&MockObject $prompt */
        $prompt = $this->createMockForIntersectionOfInterfaces(
            [PromptInterface::class, ToolDependentPromptInterface::class]
        );
        $prompt->method('getRequiredTools')->willReturn($tools);
        return $prompt;
    }

    /**
     * @param list<string> $registered
     * @param list<string> $disabled
     */
    private function check(array $registered, array $disabled): PromptToolsCheck
    {
        $registry = $this->createMock(ToolRegistryInterface::class);
        $registry->method('has')->willReturnCallback(
            static fn (string $name): bool => in_array($name, $registered, true)
        );
        $disabledTools = $this->createMock(DisabledTools::class);
        $disabledTools->method('isDisabled')->willReturnCallback(
            static fn (string $name): bool => in_array($name, $disabled, true)
        );
        return new PromptToolsCheck($registry, $disabledTools);
    }
}
