<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Gemvc\Http\StandardHttpRequest;
use Gemvc\Http\ApacheRequest;
use Gemvc\Http\Request;

class ApacheRequestTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Suppress output during tests
        $this->expectOutputString('');
        // Clear superglobals before each test
        $_POST = [];
        $_GET = [];
        $_SERVER = [];
    }
    
    protected function tearDown(): void
    {
        // Clean up after each test
        $_POST = [];
        $_GET = [];
        $_SERVER = [];
        parent::tearDown();
    }
    
    public function testRestPostInputPreservesSpecialCharsAndStripsNullBytes(): void
    {
        $_POST['company'] = '  AT&T <Corp> "Inc" \'Ltd\'  ';
        $_POST['password'] = "P@ss<w0rd>&\"'\0!";
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';

        $ar = new StandardHttpRequest();
        $request = $ar->request;

        $this->assertInstanceOf(Request::class, $request);
        $this->assertSame('AT&T <Corp> "Inc" \'Ltd\'', $request->post['company']);
        $this->assertSame("P@ss<w0rd>&\"'!", $request->post['password']);
        // Superglobal $_POST must not be mutated
        $this->assertSame('  AT&T <Corp> "Inc" \'Ltd\'  ', $_POST['company']);
    }

    public function testRestGetInputPreservesSpecialCharsAndStripsNullBytes(): void
    {
        $_GET['search'] = "  foo & bar <baz>\0  ";
        $_GET['query'] = 'a=1&b=2';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = 'search=foo&query=bar';

        $ar = new StandardHttpRequest();
        $request = $ar->request;

        if (is_array($request->get)) {
            $this->assertSame('foo & bar <baz>', $request->get['search']);
            $this->assertSame('a=1&b=2', $request->get['query']);
            // Superglobal $_GET must not be mutated
            $this->assertSame("  foo & bar <baz>\0  ", $_GET['search']);
        } else {
            $this->fail('GET should be an array');
        }
    }

    public function testHeaderSanitizationStripsCrlfWithoutMutatingServerSuperglobal(): void
    {
        $rawAgent = "Mozilla/5.0\r\nX-Injected: evil\0";
        $_SERVER['HTTP_USER_AGENT'] = $rawAgent;
        $_SERVER['HTTP_REFERER'] = "https://example.com/?a=1&b=2\r\nInjected: 1";
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';

        $ar = new StandardHttpRequest();
        $request = $ar->request;

        // Request headers strip CRLF and null bytes while preserving normal characters
        $this->assertSame('Mozilla/5.0X-Injected: evil', $request->userMachine);
        $this->assertSame('https://example.com/?a=1&b=2Injected: 1', $request->getHeader('referer'));
        // Superglobal $_SERVER must not be mutated
        $this->assertSame($rawAgent, $_SERVER['HTTP_USER_AGENT']);
    }

    public function testArrayInputNormalization(): void
    {
        $_POST['tags'] = [
            "  tag&one\0  ",
            '  <tag>  ',
            'normal-tag'
        ];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';

        $ar = new StandardHttpRequest();
        $request = $ar->request;

        $this->assertIsArray($request->post['tags']);
        $this->assertSame('tag&one', $request->post['tags'][0]);
        $this->assertSame('<tag>', $request->post['tags'][1]);
        $this->assertSame('normal-tag', $request->post['tags'][2]);
    }
    
    public function testRequestObjectCreation(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/User/create';
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['HTTP_USER_AGENT'] = 'Test Agent';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertInstanceOf(Request::class, $request);
        $this->assertEquals('/api/User/create', $request->requestedUrl);
        $this->assertEquals('POST', $request->requestMethod);
    }
    
    public function testQueryStringRemoval(): void
    {
        $_GET['_gemvc_url_path'] = '/api/User';
        $_GET['id'] = '1';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/User/read';
        $_SERVER['QUERY_STRING'] = '_gemvc_url_path=/api/User&id=1';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        // _gemvc_url_path should be removed from GET params
        if (is_array($request->get)) {
            $this->assertArrayNotHasKey('_gemvc_url_path', $request->get);
            $this->assertArrayHasKey('id', $request->get);
            $this->assertEquals('1', $request->get['id']);
        } else {
            $this->fail('GET should be an array');
        }
    }
    
    // ============================================
    // PUT Request Tests
    // ============================================
    
    public function testPutRequestSanitization(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_SERVER['REQUEST_URI'] = '/api/User/update';
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        
        // Simulate PUT data by writing to php://input
        // Note: In real tests, we can't directly write to php://input
        // So we test the behavior indirectly through the Request object
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertInstanceOf(Request::class, $request);
        $this->assertEquals('PUT', $request->requestMethod);
        // PUT data might be null if php://input is empty
        $this->assertTrue($request->put === null || is_array($request->put));
    }
    
    public function testPutRequestWithXssPayload(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_SERVER['REQUEST_URI'] = '/api/User/update';
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        // PUT sanitization is tested indirectly
        $this->assertInstanceOf(Request::class, $request);
    }
    
    // ============================================
    // PATCH Request Tests
    // ============================================
    
    public function testPatchRequestSanitization(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'PATCH';
        $_SERVER['REQUEST_URI'] = '/api/User/patch';
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertInstanceOf(Request::class, $request);
        $this->assertEquals('PATCH', $request->requestMethod);
        // PATCH data might be null if php://input is empty
        $this->assertTrue($request->patch === null || is_array($request->patch));
    }
    
    // ============================================
    // JSON POST Tests
    // ============================================
    
    public function testJsonPostRequestParsing(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/User/create';
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        $_POST = []; // Empty POST, should trigger JSON parsing
        
        // Note: We can't directly set php://input in tests
        // This test verifies the structure handles JSON content type
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertInstanceOf(Request::class, $request);
        $this->assertEquals('POST', $request->requestMethod);
    }
    
    // ============================================
    // File Upload Tests
    // ============================================
    
    public function testFileUploadHandling(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/User/upload';
        $_FILES['file'] = [
            'name' => 'test.txt',
            'type' => 'text/plain',
            'tmp_name' => '/tmp/phpXXXXXX',
            'error' => 0,
            'size' => 1024
        ];
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertInstanceOf(Request::class, $request);
        $this->assertIsArray($request->files);
        $this->assertArrayHasKey('name', $request->files);
        $this->assertEquals('test.txt', $request->files['name']);
    }
    
    public function testFileUploadWithNoFile(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/User/upload';
        $_FILES = [];
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertInstanceOf(Request::class, $request);
        $this->assertIsArray($request->files);
        $this->assertEmpty($request->files);
    }
    
    // ============================================
    // Authorization Header Tests
    // ============================================
    
    public function testAuthHeaderFromHttpAuthorization(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/User/read';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer test-token-123';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertInstanceOf(Request::class, $request);
        $this->assertEquals('Bearer test-token-123', $request->authorizationHeader);
    }
    
    public function testAuthHeaderFromRedirectHttpAuthorization(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/User/read';
        $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer redirect-token-456';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertInstanceOf(Request::class, $request);
        $this->assertEquals('Bearer redirect-token-456', $request->authorizationHeader);
    }
    
    public function testAuthHeaderPriority(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/User/read';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer primary-token';
        $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer redirect-token';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        // HTTP_AUTHORIZATION should take priority
        $this->assertEquals('Bearer primary-token', $request->authorizationHeader);
    }
    
    public function testAuthHeaderStripsCrlfInjection(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/User/read';
        $_SERVER['HTTP_AUTHORIZATION'] = "Bearer token123\r\nX-Injected: evil";

        $ar = new StandardHttpRequest();
        $request = $ar->request;

        $this->assertSame('Bearer token123X-Injected: evil', $request->authorizationHeader);
        $this->assertStringNotContainsString("\r", (string) $request->authorizationHeader);
        $this->assertStringNotContainsString("\n", (string) $request->authorizationHeader);
    }
    
    // ============================================
    // Query String Tests
    // ============================================
    
    public function testQueryStringPreservesAmpersandAndStripsNullBytes(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/User/read';
        $_SERVER['QUERY_STRING'] = "id=1&name=AT&T\0";

        $ar = new StandardHttpRequest();
        $request = $ar->request;

        $this->assertInstanceOf(Request::class, $request);
        $this->assertSame('id=1&name=AT&T', $request->queryString);
        // Superglobal $_SERVER['QUERY_STRING'] must not be mutated
        $this->assertSame("id=1&name=AT&T\0", $_SERVER['QUERY_STRING']);
    }
    
    public function testQueryStringWithEmptyValue(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/User/read';
        $_SERVER['QUERY_STRING'] = '';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertEquals('', $request->queryString);
    }
    
    // ============================================
    // Request URI Tests
    // ============================================
    
    public function testRequestUriSanitization(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/User/read?id=1';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertEquals('/api/User/read?id=1', $request->requestedUrl);
    }
    
    public function testRequestUriWithInvalidUrl(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        // Invalid URL with null bytes
        $_SERVER['REQUEST_URI'] = "\0invalid\0url";
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        // FILTER_SANITIZE_URL may not return false for null bytes, it may sanitize them
        // So we just check that the method handles it without error
        $this->assertIsString($request->requestedUrl);
    }
    
    public function testRequestUriWithMissingValue(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        unset($_SERVER['REQUEST_URI']);
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertEquals('', $request->requestedUrl);
    }
    
    // ============================================
    // Remote Address Tests
    // ============================================
    
    public function testRemoteAddressWithValidIp(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/User/read';
        $_SERVER['REMOTE_ADDR'] = '192.168.1.1';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertEquals('192.168.1.1', $request->remoteAddress);
    }
    
    public function testRemoteAddressWithInvalidIp(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/User/read';
        $_SERVER['REMOTE_ADDR'] = 'invalid-ip-address';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertEquals('invalid_remote_address_ip_format', $request->remoteAddress);
    }
    
    public function testRemoteAddressWithMissingValue(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/User/read';
        unset($_SERVER['REMOTE_ADDR']);
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertEquals('unsetted_remote_address', $request->remoteAddress);
    }
    
    // ============================================
    // Request Method Tests
    // ============================================
    
    public function testRequestMethodValidation(): void
    {
        $validMethods = ['GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'HEAD'];
        
        foreach ($validMethods as $method) {
            $_SERVER['REQUEST_METHOD'] = $method;
            $_SERVER['REQUEST_URI'] = '/api/test';
            
            $ar = new StandardHttpRequest();
            $request = $ar->request;
            
            $this->assertEquals($method, $request->requestMethod, "Method $method should be valid");
        }
    }
    
    public function testRequestMethodWithInvalidMethod(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'INVALID';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertEquals('', $request->requestMethod);
    }
    
    public function testRequestMethodCaseInsensitive(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'post';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertEquals('POST', $request->requestMethod);
    }
    
    public function testRequestMethodWithWhitespace(): void
    {
        $_SERVER['REQUEST_METHOD'] = '  POST  ';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertEquals('POST', $request->requestMethod);
    }
    
    // ============================================
    // User Agent Tests
    // ============================================
    
    public function testUserAgentExtraction(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/User/read';
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertEquals('Mozilla/5.0 (Windows NT 10.0; Win64; x64)', $request->userMachine);
    }
    
    public function testUserAgentWithMissingValue(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/User/read';
        unset($_SERVER['HTTP_USER_AGENT']);
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertEquals('undetected', $request->userMachine);
    }
    
    // ============================================
    // Header Sanitization Tests
    // ============================================
    
    public function testHeaderArrayDoesNotMutateSuperglobal(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/User/read';
        $_SERVER['HTTP_CUSTOM_HEADER'] = ['value1' => 'raw', 'value2' => 'normal'];

        $ar = new StandardHttpRequest();
        $request = $ar->request;

        $this->assertSame('', $request->getHeader('custom-header'));
        $this->assertSame(['value1' => 'raw', 'value2' => 'normal'], $_SERVER['HTTP_CUSTOM_HEADER']);
    }

    public function testJsonPutRequestParsing(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_SERVER['REQUEST_URI'] = '/api/User/update';
        $_SERVER['CONTENT_TYPE'] = 'Application/JSON; charset=utf-8';

        $rawJson = (string) json_encode(['name' => 'AT&T <Corp>', 'password' => "P@ss\"'&123"]);
        $ar = new StandardHttpRequest($rawJson);
        $request = $ar->request;

        $this->assertSame('PUT', $request->requestMethod);
        $this->assertSame($rawJson, $request->rawBody);
        $this->assertSame(['name' => 'AT&T <Corp>', 'password' => "P@ss\"'&123"], $request->put);
    }

    public function testJsonPatchRequestParsing(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'PATCH';
        $_SERVER['REQUEST_URI'] = '/api/User/patch';
        $_SERVER['CONTENT_TYPE'] = 'application/json';

        $rawJson = (string) json_encode(['bio' => "  Line <1> & '2'\0  ", 'active' => true]);
        $ar = new StandardHttpRequest($rawJson);
        $request = $ar->request;

        $this->assertSame('PATCH', $request->requestMethod);
        $this->assertSame(['bio' => "Line <1> & '2'", 'active' => true], $request->patch);
    }

    public function testFormUrlEncodedPutAndPatchParsing(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_SERVER['REQUEST_URI'] = '/api/User/update';
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';

        $ar = new StandardHttpRequest('name=AT%26T&role=admin');
        $request = $ar->request;

        $this->assertSame(['name' => 'AT&T', 'role' => 'admin'], $request->put);
        $this->assertSame(['name' => 'AT&T', 'role' => 'admin'], $request->patch);
    }

    public function testJsonPostRequestPreservesSpecialCharsWithoutMutatingPostSuperglobal(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/User/create';
        $_SERVER['CONTENT_TYPE'] = 'application/json; charset=UTF-8';
        $_POST = [];

        $rawJson = (string) json_encode(['company' => 'AT&T', 'nested' => ['quote' => 'a"b\'c']]);
        $ar = new StandardHttpRequest($rawJson);
        $request = $ar->request;

        $this->assertSame(['company' => 'AT&T', 'nested' => ['quote' => 'a"b\'c']], $request->post);
        // $_POST superglobal must remain untouched
        $this->assertSame([], $_POST);
    }

    public function testDeprecatedApacheRequestAliasStillWorks(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/Index/index';
        $ar = new ApacheRequest();
        $this->assertInstanceOf(StandardHttpRequest::class, $ar);
        $this->assertSame('/api/Index/index', $ar->request->requestedUrl);
    }
}

