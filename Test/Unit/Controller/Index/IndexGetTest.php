<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Controller\Index;

use Magebit\Mcp\Controller\Index\Index;
use Magebit\Mcp\Model\AuditLog\AuditContext;
use Magebit\Mcp\Model\AuditLog\AuditLogger;
use Magebit\Mcp\Model\Auth\TokenAuthenticator;
use Magebit\Mcp\Model\Config\ModuleConfig;
use Magebit\Mcp\Model\JsonRpc\Dispatcher;
use Magebit\Mcp\Model\Url\PublicUrlBuilder;
use Magebit\Mcp\Model\Validator\OriginValidator;
use Magebit\Mcp\Model\Validator\ProtocolVersionValidator;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use PHPUnit\Framework\TestCase;

/**
 * `GET /mcp` is answered 405 before authentication and the audit log; the server offers no SSE stream.
 */
class IndexGetTest extends TestCase
{
    public function testGetAnswers405WithAllowPostBeforeAnyStage(): void
    {
        $request = $this->createMock(HttpRequest::class);
        $request->method('getMethod')->willReturn('GET');

        $response = $this->createMock(HttpResponse::class);
        $response->expects(self::once())->method('setHttpResponseCode')->with(405);
        $response->expects(self::once())->method('setHeader')->with('Allow', 'POST', true);

        $authenticator = $this->createMock(TokenAuthenticator::class);
        $authenticator->expects(self::never())->method('authenticate');
        $auditLogger = $this->createMock(AuditLogger::class);
        $auditLogger->expects(self::never())->method('write');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $controller = new Index(
            $request,
            $response,
            $dispatcher,
            $this->createMock(OriginValidator::class),
            new ProtocolVersionValidator(),
            $authenticator,
            new AuditContext(),
            $auditLogger,
            $this->createMock(ModuleConfig::class),
            $this->createMock(PublicUrlBuilder::class)
        );

        self::assertSame($response, $controller->execute());
    }
}
