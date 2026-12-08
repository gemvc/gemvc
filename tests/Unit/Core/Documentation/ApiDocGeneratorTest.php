<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Documentation;

use Gemvc\Core\ApiDocGenerator;
use Gemvc\Core\Documentation;
use Gemvc\Core\Documentation\ParameterTableGenerator;
use Gemvc\Helper\ProjectHelper;
use Gemvc\Http\HtmlResponse;
use PHPUnit\Framework\TestCase;

class ApiDocGeneratorTest extends TestCase
{
    private string $tempRoot = '';
    private mixed $previousRootDir = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempRoot = sys_get_temp_dir() . '/gemvc_docgen_test_' . uniqid('', true);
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

    public function testSanitizationSchemasDriveAutoDocumentation(): void
    {
        $this->writeApiFixture('DocGenAbstractBase', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Api;
use Gemvc\Core\ApiService;
use Gemvc\Http\JsonResponse;
use Gemvc\Http\Response;
abstract class DocGenAbstractBase extends ApiService {
    /**
     * @http GET
     * @description Inherited health check
     */
    public function health(): JsonResponse {
        return Response::success(['ok' => true]);
    }
}
PHP);

        $this->writeApiFixture('DocGenPlainHelper', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Api;
class DocGenPlainHelper {
    public function notAnEndpoint(): void {}
}
PHP);

        $this->writeApiFixture('DocGenProduct', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Api;
use Gemvc\Http\JsonResponse;
use Gemvc\Http\Response;
/**
 * Product catalog service
 */
class DocGenProduct extends DocGenAbstractBase {
    /**
     * @http POST
     * @description Create product via validateOrFail + validateStringOrFail
     * @example /api/DocGenProduct/create
     */
    public function create(): JsonResponse {
        $this->validateOrFail([
            'name' => 'string',
            'price' => 'float',
            '?sku' => 'string',
        ]);
        $this->validateStringOrFail([
            'name' => '3|50',
            'sku' => '|20',
        ]);
        return Response::created([]);
    }

    /**
     * @http PUT
     * @description Replace product via definePutSchema
     * @parameter id int required
     */
    public function replace(): JsonResponse {
        if (!$this->request->definePutSchema([
            'id' => 'int',
            'title' => 'string',
        ])) {
            return $this->request->returnResponse();
        }
        return Response::success([]);
    }

    /**
     * @http PATCH
     * @description Patch product via definePatchSchema
     */
    public function patchItem(): JsonResponse {
        if (!$this->request->definePatchSchema([
            'id' => 'int',
            '?active' => 'bool',
        ])) {
            return $this->request->returnResponse();
        }
        return Response::success([]);
    }

    /**
     * @http GET
     * @description Search products with filterable, findable, and list-style sortable
     */
    public function search(): JsonResponse {
        $this->request->defineGetSchema(['category' => 'string']);
        $this->request->filterable(['status' => 'string']);
        $this->request->findable(['name' => 'string', 'sku' => 'string']);
        $this->request->sortable(['id', 'name', 'price']);
        return Response::success([]);
    }

    public function undocumentedMethod(): JsonResponse {
        $this->validatePosts(['token' => 'string']);
        return Response::success([]);
    }

    public function helperWithRequiredArg(int $x): JsonResponse {
        return Response::success(['x' => $x]);
    }

    public static function mockResponse(string $method): array {
        return ['response_code' => 200, 'message' => 'OK', 'data' => ['method' => $method]];
    }
}
PHP);

        $generator = new ApiDocGenerator($this->tempRoot . '/app/api');
        $docs = $generator->generate();

        // Abstract base & non-ApiService helper must not appear
        $this->assertArrayNotHasKey('docGenAbstractBase', $docs);
        $this->assertArrayNotHasKey('docGenPlainHelper', $docs);
        $this->assertArrayHasKey('docGenProduct', $docs);

        $endpoints = $docs['docGenProduct']['endpoints'];

        // Framework helpers, static mockResponse, and required-arg methods must be excluded
        $this->assertArrayNotHasKey('mockResponse', $endpoints);
        $this->assertArrayNotHasKey('requireAuth', $endpoints);
        $this->assertArrayNotHasKey('getErrors', $endpoints);
        $this->assertArrayNotHasKey('helperWithRequiredArg', $endpoints);

        // User-defined base class endpoint must be included
        $this->assertArrayHasKey('health', $endpoints);
        $this->assertSame('GET', $endpoints['health']['method']);

        // validateOrFail + validateStringOrFail
        $this->assertArrayHasKey('create', $endpoints);
        $this->assertSame([
            'name' => ['type' => 'string (length: 3..50)', 'required' => true],
            'price' => ['type' => 'float', 'required' => true],
            'sku' => ['type' => 'string (max: 20)', 'required' => false],
        ], $endpoints['create']['parameters'] ?? []);

        // definePutSchema + @parameter merged into urlparams
        $this->assertSame('PUT', $endpoints['replace']['method']);
        $this->assertSame([
            'id' => ['type' => 'int', 'required' => true],
            'title' => ['type' => 'string', 'required' => true],
        ], $endpoints['replace']['parameters'] ?? []);
        $this->assertSame([
            'id' => ['type' => 'int', 'required' => true],
        ], $endpoints['replace']['urlparams'] ?? []);

        // definePatchSchema
        $this->assertSame('PATCH', $endpoints['patchItem']['method']);
        $this->assertSame([
            'id' => ['type' => 'int', 'required' => true],
            'active' => ['type' => 'bool', 'required' => false],
        ], $endpoints['patchItem']['parameters'] ?? []);

        // Non-`list` method with defineGetSchema + filterable + findable + list-style sortable
        $this->assertSame([
            'category' => ['type' => 'string', 'required' => true],
        ], $endpoints['search']['get_parameters'] ?? []);
        $this->assertSame([
            'filters' => ['status' => ['type' => 'string', 'required' => false]],
            'sort' => [
                'id' => ['type' => 'asc|desc', 'required' => false],
                'name' => ['type' => 'asc|desc', 'required' => false],
                'price' => ['type' => 'asc|desc', 'required' => false],
            ],
            'search' => [
                'name' => ['type' => 'string', 'required' => false],
                'sku' => ['type' => 'string', 'required' => false],
            ],
        ], $endpoints['search']['query_parameters'] ?? []);

        // Undocumented method (no docblock) must not throw TypeError and defaults to POST
        $this->assertSame('POST', $endpoints['undocumentedMethod']['method']);
        $this->assertSame([
            'token' => ['type' => 'string', 'required' => true],
        ], $endpoints['undocumentedMethod']['parameters'] ?? []);
    }

    public function testParameterTableGeneratorRendersActualTables(): void
    {
        $tableGen = new ParameterTableGenerator();
        $html = $tableGen->generateParameterTable([
            'parameters' => [
                'email' => ['type' => 'email', 'required' => true],
                'bio' => ['type' => 'string', 'required' => false],
            ],
            'get_parameters' => [
                'id' => ['type' => 'int', 'required' => true],
            ],
        ]);

        $this->assertStringNotContainsString('No parameters required', $html);
        $this->assertStringContainsString('<h4>Body Parameters</h4>', $html);
        $this->assertStringContainsString('<h4>GET Parameters</h4>', $html);
        $this->assertStringContainsString('<table class="parameter-table">', $html);
        $this->assertStringContainsString('<td>email<span class="required">*</span></td>', $html);
    }

    public function testDocumentationHtmlResponseEscapesScriptTagsAndDoesNotDuplicateJs(): void
    {
        $this->writeApiFixture('DocGenXssCheck', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Api;
use Gemvc\Core\ApiService;
use Gemvc\Http\JsonResponse;
use Gemvc\Http\Response;
class DocGenXssCheck extends ApiService {
    /**
     * @http GET
     * @description Safe test </script><script>alert(1)</script>
     */
    public function info(): JsonResponse {
        return Response::success([]);
    }
}
PHP);

        $doc = new Documentation();
        $response = $doc->htmlResponse();

        $this->assertInstanceOf(HtmlResponse::class, $response);
        $this->assertSame(200, $response->getStatusCode());

        $captured = new class {
            public string $body = '';
            public function header(string $k, string $v): void {}
            public function status(int $code): void {}
            public function end(string $data): void { $this->body = $data; }
        };
        /** @phpstan-ignore argument.type */
        $response->showSwoole($captured);

        // Must hex-escape </script> inside documentationData JSON
        $this->assertStringNotContainsString('</script><script>alert(1)</script>', $captured->body);
        $this->assertStringContainsString('\\u003C\\/script\\u003E', $captured->body);

        // toggleService must be defined exactly once (no duplicate documentation.js injection)
        $this->assertSame(1, substr_count($captured->body, 'function toggleService('));
    }

    public function testCustomDocumentableToonResponseWorksInDispatcherAndDocGenerator(): void
    {
        $this->writeApiFixture('DocGenToonResponse', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Api;
use Gemvc\Response\Contracts\DocumentableResponseInterface;
use Gemvc\Response\Contracts\ResponseDocSpec;
use Gemvc\Response\Contracts\ResponseInterface;
final class DocGenToonResponse implements ResponseInterface, DocumentableResponseInterface {
    public function __construct(private string $body, private int $status = 200) {}
    public function getStatusCode(): int { return $this->status; }
    public function getContentType(): string { return self::mediaType(); }
    public function getHeaders(): array { return ['Content-Type' => self::mediaType()]; }
    public function show(): void { echo $this->body; }
    public function showSwoole(object $response): void {}
    public static function mediaType(): string { return 'text/toon'; }
    public static function documentExample(mixed $example, int $statusCode = 200): ResponseDocSpec {
        return new ResponseDocSpec(
            mediaType: self::mediaType(),
            syntaxHint: ResponseDocSpec::SYNTAX_TOON,
            exampleBody: "items[1]{id,name}:\n  1,Widget",
            statusCode: $statusCode,
            headers: ['X-Format' => 'toon'],
        );
    }
}
PHP);

        $this->writeApiFixture('DocGenAiAgent', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Api;
use Gemvc\Core\ApiService;
class DocGenAiAgent extends ApiService {
    /**
     * @http GET
     * @description Return LLM-optimized TOON payload
     */
    public function catalog(): DocGenToonResponse {
        return new DocGenToonResponse("items[1]{id,name}:\n  1,Widget", 202);
    }
}
PHP);

        // 1. Dispatcher + resolveResponseCode works on any ResponseInterface contract implementation
        $request = new \Gemvc\Http\Request();
        $request->setServiceName('DocGenAiAgent');
        $request->setMethodName('catalog');
        $dispatched = \Gemvc\Core\ApiRequestDispatcher::dispatch($request);
        $this->assertInstanceOf(\Gemvc\Response\Contracts\ResponseInterface::class, $dispatched);
        $this->assertSame(202, \Gemvc\Core\ApiRequestDispatcher::resolveResponseCode($dispatched));

        // 2. ApiDocGenerator automatically reflects DocGenToonResponse via DocumentableResponseInterface
        $docs = (new ApiDocGenerator($this->tempRoot . '/app/api'))->generate();
        $this->assertArrayHasKey('docGenAiAgent', $docs);
        $endpoint = $docs['docGenAiAgent']['endpoints']['catalog'];
        $this->assertSame('text/toon', $endpoint['response_media_type'] ?? null);
        $this->assertSame('toon', $endpoint['response_syntax'] ?? null);
        $this->assertSame("items[1]{id,name}:\n  1,Widget", $endpoint['response'] ?? null);
        $this->assertSame(['X-Format' => 'toon'], $endpoint['response_headers'] ?? null);
        $this->assertFalse($endpoint['response_is_streaming'] ?? true);
        $this->assertFalse($endpoint['response_is_binary'] ?? true);
    }

    public function testMockResponseFolderConventionAndLegacyDeprecationNotices(): void
    {
        mkdir($this->tempRoot . '/app/mockResponse/DocGenFileMock', 0777, true);
        file_put_contents(
            $this->tempRoot . '/app/mockResponse/DocGenFileMock/catalog.toon',
            "products[2]{id,name}:\n  1,Keyboard\n  2,Mouse",
        );

        mkdir($this->tempRoot . '/app/response_example', 0777, true);
        file_put_contents(
            $this->tempRoot . '/app/response_example/DocGenFileMock.oldJson.json',
            '{"response_code":200,"message":"OK","data":{"legacy":true}}',
        );

        $this->writeApiFixture('DocGenToonType', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Api;
use Gemvc\Response\Contracts\DocumentableResponseInterface;
use Gemvc\Response\Contracts\ResponseDocSpec;
use Gemvc\Response\Contracts\ResponseInterface;
final class DocGenToonType implements ResponseInterface, DocumentableResponseInterface {
    public function getStatusCode(): int { return 200; }
    public function getContentType(): string { return self::mediaType(); }
    public function getHeaders(): array { return ['Content-Type' => self::mediaType()]; }
    public function show(): void {}
    public function showSwoole(object $response): void {}
    public static function mediaType(): string { return 'text/toon'; }
    public static function documentExample(mixed $example, int $statusCode = 200): ResponseDocSpec {
        $body = is_string($example) && $example !== '' ? $example : 'empty: true';
        return new ResponseDocSpec(self::mediaType(), ResponseDocSpec::SYNTAX_TOON, $body, $statusCode);
    }
}
PHP);

        $this->writeApiFixture('DocGenFileMock', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Api;
use Gemvc\Core\ApiService;
use Gemvc\Http\JsonResponse;
use Gemvc\Http\Response;
class DocGenFileMock extends ApiService {
    /**
     * @http GET
     * @description Loaded from app/mockResponse/DocGenFileMock/catalog.toon
     */
    public function catalog(): DocGenToonType {
        return new DocGenToonType();
    }

    /**
     * @http GET
     * @description Falls back to legacy app/response_example
     */
    public function oldJson(): JsonResponse {
        return Response::success([]);
    }
}
PHP);

        $deprecations = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$deprecations): bool {
            if ($errno === E_USER_DEPRECATED) {
                $deprecations[] = $errstr;
                return true;
            }
            return false;
        });

        try {
            $docs = (new ApiDocGenerator($this->tempRoot . '/app/api'))->generate();
        } finally {
            restore_error_handler();
        }

        $endpoints = $docs['docGenFileMock']['endpoints'];

        // 1. Convention file app/mockResponse/DocGenFileMock/catalog.toon loaded directly
        $this->assertSame(
            "products[2]{id,name}:\n  1,Keyboard\n  2,Mouse",
            $endpoints['catalog']['response'] ?? null,
        );
        $this->assertSame('toon', $endpoints['catalog']['response_syntax'] ?? null);

        // 2. Legacy app/response_example still works in 5.x AND emits E_USER_DEPRECATED
        $this->assertStringContainsString('"legacy": true', $endpoints['oldJson']['response'] ?? '');
        $this->assertNotEmpty($deprecations);
        $this->assertStringContainsString('app/mockResponse/DocGenFileMock/oldJson.json', implode("\n", $deprecations));
    }

    private function writeApiFixture(string $className, string $code): void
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
