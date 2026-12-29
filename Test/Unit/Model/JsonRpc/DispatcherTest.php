<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\JsonRpc;

use InvalidArgumentException;
use Magebit\Mcp\Api\Data\TokenInterface;
use Magebit\Mcp\Api\LoggerInterface;
use Magebit\Mcp\Model\Auth\AuthenticatedContext;
use Magebit\Mcp\Model\JsonRpc\Dispatcher;
use Magebit\Mcp\Model\JsonRpc\ErrorCode;
use Magebit\Mcp\Model\JsonRpc\HandlerInterface;
use Magebit\Mcp\Model\JsonRpc\Request;
use Magebit\Mcp\Model\JsonRpc\Response;
use Magento\User\Model\User;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

class DispatcherTest extends TestCase
{
    private function context(): AuthenticatedContext
    {
        return new AuthenticatedContext(
            $this->createStub(TokenInterface::class),
            $this->createStub(User::class)
        );
    }

    /**
     * A hand-written handler: PHPUnit cannot double an interface that has a method named `method`.
     *
     * @param string $method
     * @param \Closure|null $handle
     * @return HandlerInterface
     */
    private function stubHandler(string $method, ?\Closure $handle = null): HandlerInterface
    {
        return new class ($method, $handle) implements HandlerInterface {
            public function __construct(private readonly string $name, private readonly ?\Closure $handle)
            {
            }

            public function method(): string
            {
                return $this->name;
            }

            public function handle(Request $request, AuthenticatedContext $context): Response
            {
                return ($this->handle ?? static fn (): Response => Response::success(null, []))($request, $context);
            }
        };
    }

    public function testRoutesToMatchingHandler(): void
    {
        $ctx = $this->context();
        $request = new Request(1, false, 'foo', []);
        $expected = Response::success(1, ['ok' => true]);

        $calls = [];
        $handler = $this->stubHandler('foo', function (Request $r, AuthenticatedContext $c) use (&$calls, $expected) {
            $calls[] = [$r, $c];
            return $expected;
        });

        $dispatcher = new Dispatcher([$handler], $this->createStub(LoggerInterface::class));

        $this->assertSame($expected, $dispatcher->dispatch($request, $ctx));
        $this->assertSame([[$request, $ctx]], $calls);
    }

    public function testReturnsMethodNotFoundForUnknownRequest(): void
    {
        $dispatcher = new Dispatcher([], $this->createStub(LoggerInterface::class));

        $response = $dispatcher->dispatch(new Request(7, false, 'missing', []), $this->context());

        $this->assertNotNull($response);
        $this->assertSame(7, $response->id);
        $this->assertNotNull($response->error);
        $this->assertSame(ErrorCode::METHOD_NOT_FOUND, $response->error->code);
    }

    public function testSwallowsUnknownNotification(): void
    {
        $dispatcher = new Dispatcher([], $this->createStub(LoggerInterface::class));

        $response = $dispatcher->dispatch(
            new Request(null, true, 'some/notification', []),
            $this->context()
        );

        $this->assertNull($response);
    }

    public function testWrapsHandlerExceptionInInternalError(): void
    {
        $handler = $this->stubHandler('boom', static function (): Response {
            throw new RuntimeException('kaboom');
        });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $dispatcher = new Dispatcher([$handler], $logger);

        $response = $dispatcher->dispatch(new Request('req-1', false, 'boom', []), $this->context());

        $this->assertNotNull($response);
        $this->assertSame('req-1', $response->id);
        $this->assertNotNull($response->error);
        $this->assertSame(ErrorCode::INTERNAL_ERROR, $response->error->code);
    }

    public function testSwallowsHandlerExceptionOnNotification(): void
    {
        $handler = $this->stubHandler('boom', static function (): Response {
            throw new RuntimeException('kaboom');
        });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $dispatcher = new Dispatcher([$handler], $logger);

        $response = $dispatcher->dispatch(new Request(null, true, 'boom', []), $this->context());

        $this->assertNull($response);
    }

    public function testRejectsNonHandlerInstance(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/handlers must implement/');

        /** @var array<int, HandlerInterface> $bogusHandlers */
        $bogusHandlers = [new stdClass()];
        new Dispatcher($bogusHandlers, $this->createStub(LoggerInterface::class));
    }

    public function testRejectsDuplicateMethodRegistration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Duplicate.+dup/');

        new Dispatcher(
            [$this->stubHandler('dup'), $this->stubHandler('dup')],
            $this->createStub(LoggerInterface::class)
        );
    }
}
