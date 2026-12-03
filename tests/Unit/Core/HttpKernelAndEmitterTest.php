<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use Gemvc\Core\HttpKernel;
use Gemvc\Core\RouteResolver;
use Gemvc\Http\Emitter\ClassicResponseEmitter;
use Gemvc\Http\Emitter\SwooleResponseEmitter;
use Gemvc\Http\JsonResponse;
use Gemvc\Http\Request;
use Gemvc\Http\Response;
use PHPUnit\Framework\TestCase;

class HttpKernelAndEmitterTest extends TestCase
{
    public function testRouteResolverApiPrefixMode(): void
    {
        $request = new Request();
        $request->requestedUrl = '/api/user/create?debug=1';

        $isApi = RouteResolver::resolve($request, RouteResolver::MODE_API_PREFIX);

        $this->assertTrue($isApi);
        $this->assertSame('User', $request->getServiceName());
        $this->assertSame('create', $request->getMethodName());
    }

    public function testRouteResolverApiPrefixRootDefaultsToIndex(): void
    {
        $request = new Request();
        $request->requestedUrl = '/';

        $isApi = RouteResolver::resolve($request, RouteResolver::MODE_API_PREFIX);

        $this->assertTrue($isApi);
        $this->assertSame('Index', $request->getServiceName());
        $this->assertSame('index', $request->getMethodName());
    }

    public function testRouteResolverApiPrefixNonApiPathReturnsFalse(): void
    {
        $request = new Request();
        $request->requestedUrl = '/dashboard/overview';

        $isApi = RouteResolver::resolve($request, RouteResolver::MODE_API_PREFIX);

        $this->assertFalse($isApi);
        $this->assertSame('Dashboard', $request->getServiceName());
        $this->assertSame('overview', $request->getMethodName());
    }

    public function testRouteResolverDirectModeForSwoole(): void
    {
        $request = new Request();
        $request->requestedUrl = '/product/list?page_number=2';

        $isApi = RouteResolver::resolve($request, RouteResolver::MODE_DIRECT);

        $this->assertTrue($isApi);
        $this->assertSame('Product', $request->getServiceName());
        $this->assertSame('list', $request->getMethodName());
    }

    public function testHttpKernelHandleRejectsNonApiWhenApiOnly(): void
    {
        $request = new Request();
        $request->requestedUrl = '/about';

        $kernel = new HttpKernel();
        $response = $kernel->handle($request, RouteResolver::MODE_API_PREFIX, true);

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(404, $response->response_code);
    }

    public function testClassicResponseEmitterEmitsJsonAndSetsResponseCode(): void
    {
        $request = new Request();
        $response = Response::created(['id' => 42], 1, 'created');
        $emitter = new ClassicResponseEmitter();

        ob_start();
        @$emitter->emit($response, $request);
        $output = (string) ob_get_clean();

        $this->assertSame(201, $request->_http_response_code);
        $decoded = json_decode($output, true);
        $this->assertIsArray($decoded);
        $this->assertSame(201, $decoded['response_code']);
        $this->assertSame(42, $decoded['data']['id']);
    }

    public function testSwooleResponseEmitterEmitsAndSetsResponseCode(): void
    {
        $request = new Request();
        $response = Response::success(['ok' => true]);
        $emitter = new SwooleResponseEmitter();

        $native = new class {
            /** @var array<string, string> */
            public array $headers = [];
            public ?int $statusCode = null;
            public ?string $body = null;

            public function header(string $name, string $value): void
            {
                $this->headers[$name] = $value;
            }

            public function status(int $code, ?string $message = null): void
            {
                $this->statusCode = $code;
            }

            public function end(string $data): void
            {
                $this->body = $data;
            }
        };

        $emitter->emit($response, $request, $native);

        $this->assertSame(200, $request->_http_response_code);
        $this->assertSame(200, $native->statusCode);
        $this->assertSame('application/json', $native->headers['Content-Type']);
        $this->assertNotNull($native->body);
    }

    public function testSwooleResponseEmitterThrowsWithoutNativeResponse(): void
    {
        $emitter = new SwooleResponseEmitter();
        $this->expectException(\InvalidArgumentException::class);
        $emitter->emit(Response::success([]), new Request(), null);
    }
}
