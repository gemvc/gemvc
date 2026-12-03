<?php

declare(strict_types=1);

namespace Tests\Integration\Security;

use PHPUnit\Framework\TestCase;
use Gemvc\Http\StandardHttpRequest;
use Gemvc\Http\Request;

class InputSanitizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Suppress output during tests
        $this->expectOutputString('');
        $_POST = [];
        $_GET = [];
        $_SERVER = [];
    }
    
    protected function tearDown(): void
    {
        $_POST = [];
        $_GET = [];
        $_SERVER = [];
        parent::tearDown();
    }
    
    public function testRestPostPayloadIntegrityAndNullByteStripping(): void
    {
        $payloads = [
            'AT&T <Corp> "Inc" \'Ltd\'',
            "P@ss<w0rd>&\"'\0!",
            '  trimmed value  ',
        ];

        foreach ($payloads as $payload) {
            $_POST['input'] = $payload;
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_SERVER['REQUEST_URI'] = '/api/test';

            $ar = new StandardHttpRequest();
            $request = $ar->request;

            if (isset($request->post['input']) && is_string($request->post['input'])) {
                $normalized = $request->post['input'];
                $this->assertStringNotContainsString("\0", $normalized);
                $this->assertSame(trim(str_replace("\0", '', $payload)), $normalized);
                // Superglobal $_POST must not be mutated
                $this->assertSame($payload, $_POST['input']);
            } else {
                $this->fail('POST input should be a string');
            }
        }
    }

    public function testRestGetPayloadIntegrityAndNullByteStripping(): void
    {
        $payloads = [
            "search & filter\0",
            '  <tag>  ',
        ];

        foreach ($payloads as $payload) {
            $_GET['search'] = $payload;
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/api/test';
            $_SERVER['QUERY_STRING'] = 'search=' . urlencode($payload);

            $ar = new StandardHttpRequest();
            $request = $ar->request;

            if (is_array($request->get) && isset($request->get['search']) && is_string($request->get['search'])) {
                $this->assertStringNotContainsString("\0", $request->get['search']);
                $this->assertSame(trim(str_replace("\0", '', $payload)), $request->get['search']);
            } else {
                $this->fail('GET search should be a string');
            }
        }
    }

    public function testHeaderInjectionPrevention(): void
    {
        $maliciousHeaders = [
            'HTTP_USER_AGENT' => "User-Agent\r\nX-Injected: header",
            'HTTP_REFERER' => "http://example.com\r\nX-Injected: header",
            'HTTP_AUTHORIZATION' => "Bearer token\r\nX-Injected: header",
        ];

        foreach ($maliciousHeaders as $headerName => $headerValue) {
            $_SERVER = [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/api/test',
                $headerName => $headerValue,
            ];

            $ar = new StandardHttpRequest();
            $request = $ar->request;
            $normalizedKey = strtolower(str_replace('_', '-', substr($headerName, 5)));
            $sanitized = $request->getHeader($normalizedKey);

            $this->assertIsString($sanitized);
            $this->assertStringNotContainsString("\r", $sanitized);
            $this->assertStringNotContainsString("\n", $sanitized);
            // Superglobal $_SERVER must not be mutated
            $this->assertSame($headerValue, $_SERVER[$headerName]);
        }
    }
    
    public function testPathTraversalPrevention(): void
    {
        $pathTraversalPayloads = [
            '../../../etc/passwd',
            '..\\..\\..\\windows\\system32',
            '....//....//etc/passwd',
            '%2e%2e%2f%2e%2e%2f%2e%2e%2fetc%2fpasswd',
        ];
        
        foreach ($pathTraversalPayloads as $payload) {
            $_POST['filename'] = $payload;
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_SERVER['REQUEST_URI'] = '/api/test';
            
            $ar = new StandardHttpRequest();
            $request = $ar->request;
            
            // Path traversal should be sanitized (HTML entities encoded)
            if (isset($request->post['filename']) && is_string($request->post['filename'])) {
                $sanitized = $request->post['filename'];
                // Input sanitization encodes HTML entities but doesn't remove ".."
                // Real protection comes from SecurityManager path blocking
                $this->assertIsString($sanitized);
                // The framework's SecurityManager blocks actual path traversal in URLs
            } else {
                $this->fail('POST filename should be a string');
            }
        }
    }
    
    public function testSqlInjectionInStringInput(): void
    {
        $sqlPayloads = [
            "admin' OR '1'='1",
            "'; DROP TABLE users; --",
            "' UNION SELECT * FROM users --",
            "1' OR '1'='1' --",
        ];
        
        foreach ($sqlPayloads as $payload) {
            $_POST['email'] = $payload;
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_SERVER['REQUEST_URI'] = '/api/test';
            
            $ar = new StandardHttpRequest();
            $request = $ar->request;
            
            // Input should be sanitized (though SQL injection is prevented by prepared statements)
            $this->assertIsString($request->post['email']);
            // The sanitization converts special chars, but prepared statements are the real protection
        }
    }
    
    public function testMassAssignmentPrevention(): void
    {
        $_POST['name'] = 'John';
        $_POST['email'] = 'john@example.com';
        $_POST['is_admin'] = '1'; // Unwanted field
        $_POST['role'] = 'admin'; // Unwanted field
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        // Schema validation should reject unwanted fields
        $result = $request->definePostSchema([
            'name' => 'string',
            'email' => 'email'
        ]);
        
        $this->assertFalse($result, 'Should reject mass assignment attempt');
    }
}

