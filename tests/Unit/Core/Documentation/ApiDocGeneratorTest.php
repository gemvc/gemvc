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
