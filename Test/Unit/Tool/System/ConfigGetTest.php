<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Tool\System;

use Magebit\Mcp\Exception\ForbiddenException;
use Magebit\Mcp\Model\Config\ConfigReader;
use Magebit\Mcp\Tool\System\ConfigGet;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ConfigGetTest extends TestCase
{
    /**
     * @phpstan-var ConfigReader&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private ConfigReader&MockObject $reader;

    private ConfigGet $tool;

    protected function setUp(): void
    {
        $this->reader = $this->createMock(ConfigReader::class);
        $this->tool = new ConfigGet($this->reader);
    }

    public function testReadingNeedsTheConfigurationPermission(): void
    {
        self::assertSame('Magento_Config::config', $this->tool->getUnderlyingAclResource());
    }

    public function testReadingNeedsTheResourcesTheReaderNamesForThePath(): void
    {
        $this->reader->method('resourcesFor')->with('carriers/*/active')
            ->willReturn(['Magento_Shipping::carriers']);

        self::assertSame(
            ['Magento_Shipping::carriers'],
            $this->tool->getContextualAclResources(['path' => 'carriers/*/active'])
        );
    }

    public function testMalformedArgumentsAndRefusedPathsResolveToNoContextualResources(): void
    {
        $this->reader->method('resourcesFor')->willReturn(null);

        self::assertSame([], $this->tool->getContextualAclResources(['path' => ['not', 'a', 'string']]));
        self::assertSame([], $this->tool->getContextualAclResources([]));
        self::assertSame([], $this->tool->getContextualAclResources(['path' => 'undeclared/x/y']));
    }

    /**
     * An error while looking up the section's permission reaches the caller, which refuses the call, instead of
     * reading as "no section permission needed".
     *
     * @return void
     */
    public function testAnErrorResolvingThePermissionIsNotSwallowed(): void
    {
        $this->reader->method('resourcesFor')->willThrowException(new RuntimeException('structure'));

        $this->expectException(RuntimeException::class);
        $this->tool->getContextualAclResources(['path' => 'general/store_information/name']);
    }

    public function testArgumentsReachTheReaderWithDefaults(): void
    {
        $this->reader->expects(self::once())->method('read')
            ->with('general/country/allow', 'default', null, 'summary', 0)
            ->willReturn(['entries' => [], 'truncated' => false]);

        $this->tool->execute(['path' => 'general/country/allow']);
    }

    public function testExplicitArgumentsReachTheReader(): void
    {
        $this->reader->expects(self::once())->method('read')
            ->with('payment/*/active', 'websites', 'base', 'full', 4000)
            ->willReturn(['entries' => [], 'truncated' => false]);

        $this->tool->execute([
            'path' => 'payment/*/active',
            'scope' => 'websites',
            'scope_code' => 'base',
            'detail' => 'full',
            'offset' => 4000,
        ]);
    }

    public function testTheResultIsTheEntriesAndTheTruncatedFlag(): void
    {
        $entries = [['path' => 'general/country/allow', 'scope' => 'default', 'scope_code' => null, 'value' => 'US']];
        $this->reader->method('read')->willReturn(['entries' => $entries, 'truncated' => false]);

        $result = $this->tool->execute(['path' => 'general/country/allow']);

        self::assertSame(['entries' => $entries, 'truncated' => false], $this->decode($result->getContent()));
        self::assertSame('general/country/allow', $result->getAuditSummary()['path']);
        self::assertSame(1, $result->getAuditSummary()['entries']);
    }

    public function testATruncatedResultSaysHowToNarrowTheRequest(): void
    {
        $this->reader->method('read')->willReturn(['entries' => [], 'truncated' => true]);

        $payload = $this->decode($this->tool->execute(['path' => 'payment/*/active', 'scope' => 'websites'])->getContent());

        self::assertTrue($payload['truncated']);
        self::assertIsString($payload['hint']);
        self::assertStringContainsString('scope_code', $payload['hint']);
    }

    public function testARefusedPathIsForbidden(): void
    {
        $this->reader->method('read')->willThrowException(new ForbiddenException('Path refused.'));

        $this->expectException(ForbiddenException::class);
        $this->tool->execute(['path' => 'magebit_mcp/tools/disabled']);
    }

    public function testAnUnknownScopeCodeFailsWithTheReadersMessage(): void
    {
        $this->reader->method('read')->willThrowException(new LocalizedException(__('Unknown website code "x".')));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Unknown website code "x".');
        $this->tool->execute(['path' => 'carriers/flatrate/active', 'scope' => 'websites', 'scope_code' => 'x']);
    }

    public function testPathIsRequired(): void
    {
        $this->reader->expects(self::never())->method('read');

        $this->expectException(LocalizedException::class);
        $this->tool->execute([]);
    }

    public function testSchemaAcceptsTheThreePathFormsAndTheLevelArguments(): void
    {
        /** @var array{required: array<int, string>, properties: array<string, array<string, mixed>>} $schema */
        $schema = $this->tool->getInputSchema();

        self::assertSame(['path'], $schema['required']);
        self::assertSame(['path', 'scope', 'scope_code', 'detail', 'offset'], array_keys($schema['properties']));
        $patternSource = $schema['properties']['path']['pattern'];
        self::assertIsString($patternSource);
        $pattern = '#' . $patternSource . '#';
        foreach (['general/country/allow', 'carriers/flatrate', 'payment/*/active'] as $path) {
            self::assertSame(1, preg_match($pattern, $path), $path);
        }
        self::assertSame(0, preg_match($pattern, 'payment'));
        self::assertSame(0, preg_match($pattern, 'payment/../active'));
        self::assertSame(['summary', 'full'], $schema['properties']['detail']['enum']);
        self::assertSame(0, $schema['properties']['offset']['minimum']);
    }

    /**
     * @param array<int, array<string, mixed>> $content
     * @return array<string, mixed>
     */
    private function decode(array $content): array
    {
        $text = $content[0]['text'] ?? null;
        self::assertIsString($text);
        $decoded = json_decode($text, true);
        self::assertIsArray($decoded);
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
