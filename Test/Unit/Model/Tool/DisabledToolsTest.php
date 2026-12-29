<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\Tool;

use Magebit\Mcp\Model\Tool\DisabledTools;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DisabledToolsTest extends TestCase
{
    /**
     * @var ScopeConfigInterface&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private ScopeConfigInterface&MockObject $scopeConfig;

    /**
     * @var WriterInterface&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private WriterInterface&MockObject $writer;

    /**
     * @var TypeListInterface&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private TypeListInterface&MockObject $cacheTypeList;

    /**
     * @var AdapterInterface&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private AdapterInterface&MockObject $connection;

    /**
     * @var LockManagerInterface&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private LockManagerInterface&MockObject $lockManager;

    private DisabledTools $disabledTools;

    protected function setUp(): void
    {
        $this->scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $this->writer = $this->createMock(WriterInterface::class);
        $this->cacheTypeList = $this->createMock(TypeListInterface::class);
        $this->connection = $this->createMock(AdapterInterface::class);
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $this->connection->method('select')->willReturn($select);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturn(true);
        $this->disabledTools = new DisabledTools(
            $this->scopeConfig,
            $this->writer,
            $this->cacheTypeList,
            $resource,
            $this->lockManager
        );
    }

    /**
     * The stored value the locked change reads, as a saved row that the writer then updates.
     *
     * @param string|null $value
     * @return void
     */
    private function stored(?string $value): void
    {
        $this->connection->method('fetchOne')->willReturnCallback(static function () use (&$value) {
            return $value ?? false;
        });
        $this->writer->method('save')->willReturnCallback(
            function (string $path, string $new) use (&$value): WriterInterface {
                $value = $new;
                return $this->writer;
            }
        );
    }

    public function testGetAllParsesNewlineSeparatedAndSkipsBlanks(): void
    {
        $this->scopeConfig->method('getValue')
            ->with('magebit_mcp/tools/disabled')
            ->willReturn("cms.page.update\n\n  sales.order.cancel  \n");
        $this->assertSame(['cms.page.update', 'sales.order.cancel'], $this->disabledTools->getAll());
    }

    public function testGetAllEmptyWhenUnset(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);
        $this->assertSame([], $this->disabledTools->getAll());
    }

    public function testIsDisabled(): void
    {
        $this->scopeConfig->method('getValue')->willReturn("cms.page.update");
        $this->assertTrue($this->disabledTools->isDisabled('cms.page.update'));
        $this->assertFalse($this->disabledTools->isDisabled('cms.page.get'));
    }

    public function testSetDisabledAddsSavesAndCleansConfigCache(): void
    {
        $this->stored('cms.page.update');
        $this->writer->expects($this->once())
            ->method('save')
            ->with('magebit_mcp/tools/disabled', "cms.page.update\nsales.order.cancel");
        $this->cacheTypeList->expects($this->once())->method('cleanType')->with('config');

        $this->disabledTools->setDisabled('sales.order.cancel', true);
    }

    public function testSetDisabledIsIdempotentOnDuplicate(): void
    {
        $this->stored('cms.page.update');
        $this->writer->expects($this->never())->method('save');
        $this->disabledTools->setDisabled('cms.page.update', true);
    }

    public function testSetEnabledRemovesAndSaves(): void
    {
        $this->stored("cms.page.update\nsales.order.cancel");
        $this->writer->expects($this->once())
            ->method('save')
            ->with('magebit_mcp/tools/disabled', 'sales.order.cancel');
        $this->disabledTools->setDisabled('cms.page.update', false);
    }

    public function testGetAllMemoizesAcrossRepeatedCalls(): void
    {
        $this->scopeConfig->expects($this->once())
            ->method('getValue')
            ->with('magebit_mcp/tools/disabled')
            ->willReturn("cms.page.update\nsales.order.cancel");

        $this->assertTrue($this->disabledTools->isDisabled('cms.page.update'));
        $this->assertTrue($this->disabledTools->isDisabled('sales.order.cancel'));
        $this->assertFalse($this->disabledTools->isDisabled('catalog.product.delete'));
        $this->assertSame(['cms.page.update', 'sales.order.cancel'], $this->disabledTools->getAll());
    }

    public function testSetDisabledReportsWhetherTheListChanged(): void
    {
        $this->stored('cms.page.update');

        $this->assertTrue($this->disabledTools->setDisabled('sales.order.cancel', true));
        $this->assertFalse($this->disabledTools->setDisabled('sales.order.cancel', true));
        $this->assertTrue($this->disabledTools->setDisabled('sales.order.cancel', false));
    }

    public function testSetDisabledTwiceKeepsBothChanges(): void
    {
        $this->stored('cms.page.update');
        $this->cacheTypeList->expects($this->exactly(2))->method('cleanType')->with('config');

        $this->disabledTools->setDisabled('sales.order.cancel', true);
        $this->disabledTools->setDisabled('catalog.product.delete', true);

        $this->assertSame(
            ['cms.page.update', 'sales.order.cancel', 'catalog.product.delete'],
            $this->disabledTools->getAll()
        );
    }

    public function testSetDisabledStartsFromTheStoredListNotTheRequestsCopy(): void
    {
        // Another request saved a disable after this one loaded its list.
        $this->scopeConfig->method('getValue')->willReturn('cms.page.update');
        $this->stored("cms.page.update\nsales.order.cancel");
        $this->writer->expects($this->once())->method('save')
            ->with('magebit_mcp/tools/disabled', "cms.page.update\nsales.order.cancel\ncatalog.product.delete");

        $this->assertSame(['cms.page.update'], $this->disabledTools->getAll());
        $this->assertTrue($this->disabledTools->setDisabled('catalog.product.delete', true));
    }

    public function testSetDisabledReleasesTheLock(): void
    {
        $this->stored(null);
        $this->lockManager->expects($this->once())->method('unlock');

        $this->disabledTools->setDisabled('cms.page.update', true);
    }
}
