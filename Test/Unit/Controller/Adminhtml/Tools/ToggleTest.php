<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Controller\Adminhtml\Tools;

use Magebit\Mcp\Api\ToolRegistryInterface;
use Magebit\Mcp\Controller\Adminhtml\Tools\Toggle;
use Magebit\Mcp\Exception\ToolListBusyException;
use Magebit\Mcp\Model\Tool\DisabledTools;
use Magebit\Mcp\Model\Tool\DisabledToolsPin;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Backend\Model\View\Result\RedirectFactory;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A toggle changes the turned-off list only when the list can change and the tool is not already in the
 * requested state, and it never confirms a change it did not make.
 */
class ToggleTest extends TestCase
{
    /**
     * @phpstan-var ManagerInterface&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private ManagerInterface&MockObject $messages;

    /**
     * @phpstan-var DisabledTools&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private DisabledTools&MockObject $disabledTools;

    protected function setUp(): void
    {
        $this->messages = $this->createMock(ManagerInterface::class);
        $this->disabledTools = $this->createMock(DisabledTools::class);
    }

    public function testAPinnedListRefusesTheToggle(): void
    {
        $this->disabledTools->expects(self::never())->method('setDisabled');
        $this->messages->expects(self::once())->method('addErrorMessage')
            ->with(self::stringContains('deployment configuration'));
        $this->messages->expects(self::never())->method('addSuccessMessage');

        $this->controller(true, '1')->execute();
    }

    public function testAnUnpinnedListSavesAndConfirms(): void
    {
        $this->disabledTools->expects(self::once())->method('setDisabled')->with('system.whoami', true)
            ->willReturn(true);
        $this->messages->expects(self::once())->method('addSuccessMessage')
            ->with(self::stringContains('disabled'));

        $this->controller(false, '1')->execute();
    }

    public function testAToggleThatChangesNothingOnlyGetsANotice(): void
    {
        $this->disabledTools->expects(self::once())->method('setDisabled')->with('system.whoami', true)
            ->willReturn(false);
        $this->messages->expects(self::once())->method('addNoticeMessage')
            ->with(self::stringContains('already disabled'));
        $this->messages->expects(self::never())->method('addSuccessMessage');

        $this->controller(false, '1')->execute();
    }

    public function testABusyListAnswersWithTheRetryMessage(): void
    {
        $this->disabledTools->method('setDisabled')
            ->willThrowException(new ToolListBusyException(__('The list is being changed. Try again.')));
        $this->messages->expects(self::once())->method('addErrorMessage')->with(self::stringContains('Try again'));
        $this->messages->expects(self::never())->method('addSuccessMessage');
        $this->messages->expects(self::never())->method('addNoticeMessage');

        $this->controller(false, '1')->execute();
    }

    /**
     * @param bool $pinned
     * @param string $disabled
     * @return Toggle
     */
    private function controller(bool $pinned, string $disabled): Toggle
    {
        $registry = $this->createMock(ToolRegistryInterface::class);
        $registry->method('has')->willReturn(true);
        $checker = $this->createMock(DisabledToolsPin::class);
        $checker->method('isPinned')->willReturn($pinned);

        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnMap([['tool', null, 'system.whoami'], ['disabled', null, $disabled]]);
        $redirect = $this->createMock(Redirect::class);
        $redirectFactory = $this->createMock(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);
        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getMessageManager')->willReturn($this->messages);
        $context->method('getResultRedirectFactory')->willReturn($redirectFactory);

        return new Toggle($context, $registry, $this->disabledTools, $checker);
    }
}
