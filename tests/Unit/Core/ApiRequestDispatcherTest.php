<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use Gemvc\Core\ApiRequestDispatcher;
use Gemvc\Core\ApiService;
use Gemvc\Core\Apm\ApmInterface;
use Gemvc\Helper\ProjectHelper;
use Gemvc\Http\HtmlResponse;
use Gemvc\Http\JsonResponse;
use Gemvc\Http\Request;
use Gemvc\Http\Response;
use PHPUnit\Framework\TestCase;

class ApiRequestDispatcherTest extends TestCase
{
    private string $tempRoot = '';
    private mixed $previousRootDir = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempRoot = sys_get_temp_dir() . '/gemvc_dispatcher_test_' . uniqid('', true);
        mkdir($this->tempRoot . '/app/api', 0777, true);

        $ref = new \ReflectionProperty(ProjectHelper::class, 'rootDir');
        $this->previousRootDir = $ref->getValue();
        $ref->setValue(null, $this->tempRoot);
    }

    protected function tearDown(): void
    {
        $ref = new \ReflectionProperty(ProjectHelper::class, 'rootDir');
        $ref->setValue(null, $this->previousRootDir);

        $this->removeDirectory($this->tempRoot);

        parent::tearDown();
    }

    public function testResolveResponseCodeReadsHtmlResponseStatus(): void
    {
        $okHtml = new HtmlResponse('<h1>OK</h1>', 200);
        $notFoundHtml = new HtmlResponse('<h1>Not Found</h1>', 404);
        $errorHtml = new HtmlResponse('<h1>Error</h1>', 503);

        $this->assertSame(200, $okHtml->getStatusCode());
        $this->assertSame(404, $notFoundHtml->getStatusCode());
        $this->assertSame(503, $errorHtml->getStatusCode());

        $this->assertSame(200, ApiRequestDispatcher::resolveResponseCode($okHtml));
        $this->assertSame(404, ApiRequestDispatcher::resolveResponseCode($notFoundHtml));
        $this->assertSame(503, ApiRequestDispatcher::resolveResponseCode($errorHtml));
        $this->assertSame(201, ApiRequestDispatcher::resolveResponseCode(Response::created(['id' => 1])));
    }

    /**
     * @dataProvider invalidServiceNameProvider
     */
    public function testDispatchRejectsInvalidOrTraversalServiceNames(string $serviceName): void
    {
        $request = new Request();
        $request->setServiceName($serviceName);
        $request->setMethodName('index');

        $response = ApiRequestDispatcher::dispatch($request);

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(404, $response->response_code);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidServiceNameProvider(): array
    {
        return [
            'dot-dot traversal' => ['../Secret'],
            'nested path' => ['Sub/User'],
            'backslash' => ['Sub\\User'],
            'starts with digit' => ['123Service'],
            'empty' => [''],
            'contains dot' => ['User.php'],
        ];
    }

    public function testDispatchRejectsAbstractServiceBeforeInstantiation(): void
    {
        $this->writeServiceFile('DispatcherAbstractBase', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Api;
use Gemvc\Core\ApiService;
abstract class DispatcherAbstractBase extends ApiService {}
PHP);

        $request = new Request();
        $request->setServiceName('DispatcherAbstractBase');
        $request->setMethodName('index');

        $response = ApiRequestDispatcher::dispatch($request);

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(404, $response->response_code);
    }

    public function testDispatchRejectsNonApiServiceWithoutExecutingConstructor(): void
    {
        $this->writeServiceFile('DispatcherNonService', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Api;
class DispatcherNonService {
    public static bool $constructed = false;
    public function __construct(\Gemvc\Http\Request $request) {
        self::$constructed = true;
    }
}
PHP);

        $request = new Request();
        $request->setServiceName('DispatcherNonService');
        $request->setMethodName('index');

        $response = ApiRequestDispatcher::dispatch($request);

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(500, $response->response_code);
        /** @var class-string $fqcn */
        $fqcn = 'App\\Api\\DispatcherNonService';
        $this->assertFalse($fqcn::$constructed);
    }

    public function testDispatchPropagatesConstructorThrowableAndRecordsInApm(): void
    {
        $this->writeServiceFile('DispatcherBrokenCtor', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Api;
use Gemvc\Core\ApiService;
use Gemvc\Http\Request;
class DispatcherBrokenCtor extends ApiService {
    public function __construct(Request $request) {
        parent::__construct($request);
        throw new \RuntimeException('DB connection secret leak test');
    }
}
PHP);

        $apm = $this->createMock(ApmInterface::class);
        $apm->expects($this->once())
            ->method('recordException')
            ->with([], $this->isInstanceOf(\RuntimeException::class));

        $request = new Request();
        $request->setApm($apm);
        $request->setServiceName('DispatcherBrokenCtor');
        $request->setMethodName('index');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('DB connection secret leak test');

        ApiRequestDispatcher::dispatch($request);
    }

    /**
     * @dataProvider blockedMethodProvider
     */
    public function testDispatchBlocksFrameworkMagicStaticProtectedAndArgMethods(string $methodName): void
    {
        $this->ensureValidDispatchServiceLoaded();

        $request = new Request();
        $request->setServiceName('DispatcherSampleService');
        $request->setMethodName($methodName);

        $response = ApiRequestDispatcher::dispatch($request);

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(404, $response->response_code, "Method '$methodName' must not be dispatchable");
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function blockedMethodProvider(): array
    {
        return [
            'constructor' => ['__construct'],
            'magic __get' => ['__get'],
            'magic __construct uppercase' => ['__CONSTRUCT'],
            'framework requireAuth' => ['requireAuth'],
            'framework requireAuth uppercase' => ['REQUIREAUTH'],
            'framework requireInternalService' => ['requireInternalService'],
            'framework requireRateLimit' => ['requireRateLimit'],
            'framework requireRateLimitApcu' => ['requireRateLimitApcu'],
            'framework requireRateLimitRedis' => ['requireRateLimitRedis'],
            'framework requireRateLimitBoth' => ['requireRateLimitBoth'],
            'framework getErrors' => ['getErrors'],
            'framework hasErrors' => ['hasErrors'],
            'framework clearErrors' => ['clearErrors'],
            'framework parseJsonPostData' => ['parseJsonPostData'],
            'static mockResponse' => ['mockResponse'],
            'protected validatePosts' => ['validatePosts'],
            'protected helper' => ['protectedHelper'],
            'private helper' => ['privateHelper'],
            'static user helper' => ['staticHelper'],
            'public method with required param' => ['needsRequiredArg'],
            'invalid chars' => ['ping;rm'],
        ];
    }

    public function testDispatchAllowsConcreteEndpointsInheritedIndexAndUserBaseMethods(): void
    {
        $this->ensureValidDispatchServiceLoaded();

        // 1. Concrete endpoint
        $req1 = new Request();
        $req1->setServiceName('DispatcherSampleService');
        $req1->setMethodName('ping');
        $res1 = ApiRequestDispatcher::dispatch($req1);
        $this->assertInstanceOf(JsonResponse::class, $res1);
        $this->assertSame(200, $res1->response_code);

        // 2. Inherited ApiService::index()
        $req2 = new Request();
        $req2->setServiceName('DispatcherSampleService');
        $req2->setMethodName('index');
        $res2 = ApiRequestDispatcher::dispatch($req2);
        $this->assertInstanceOf(JsonResponse::class, $res2);
        $this->assertSame(200, $res2->response_code);

        // 3. Inherited method from a user-defined base service class
        $req3 = new Request();
        $req3->setServiceName('DispatcherSampleService');
        $req3->setMethodName('sharedHealth');
        $res3 = ApiRequestDispatcher::dispatch($req3);
        $this->assertInstanceOf(JsonResponse::class, $res3);
        $this->assertSame(200, $res3->response_code);
    }

    public function testApiServiceErrorInitializedIndexNamespaceSafeAndRawBodyParsed(): void
    {
        $request = new Request();
        $request->headers['content-type'] = 'application/json';
        $request->rawBody = '{"email":"dev@gemvc.de","age":30}';

        $service = new class ($request) extends ApiService {
        };

        $this->assertNull($service->error);

        $indexResponse = $service->index();
        $this->assertInstanceOf(JsonResponse::class, $indexResponse);
        $this->assertSame(200, $indexResponse->response_code);

        $service->parseJsonPostData();
        $this->assertSame(['email' => 'dev@gemvc.de', 'age' => 30], $request->post);
    }

    private function ensureValidDispatchServiceLoaded(): void
    {
        $this->writeServiceFile('DispatcherUserBase', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Api;
use Gemvc\Core\ApiService;
use Gemvc\Http\JsonResponse;
use Gemvc\Http\Response;
abstract class DispatcherUserBase extends ApiService {
    public function sharedHealth(): JsonResponse {
        return Response::success(['healthy' => true]);
    }
}
PHP);

        $this->writeServiceFile('DispatcherSampleService', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Api;
use Gemvc\Http\JsonResponse;
use Gemvc\Http\Response;
class DispatcherSampleService extends DispatcherUserBase {
    public function ping(): JsonResponse {
        return Response::success(['pong' => true]);
    }
    public function needsRequiredArg(int $id): JsonResponse {
        return Response::success(['id' => $id]);
    }
    public static function staticHelper(): JsonResponse {
        return Response::success([]);
    }
    protected function protectedHelper(): JsonResponse {
        return Response::success([]);
    }
    private function privateHelper(): JsonResponse {
        return Response::success([]);
    }
}
PHP);
    }

    private function writeServiceFile(string $className, string $code): void
    {
        $path = $this->tempRoot . '/app/api/' . $className . '.php';
        file_put_contents($path, $code);
        if (!class_exists('App\\Api\\' . $className, false)) {
            require_once $path;
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($full)) {
                $this->removeDirectory($full);
            } else {
                @unlink($full);
            }
        }
        @rmdir($dir);
    }
}
