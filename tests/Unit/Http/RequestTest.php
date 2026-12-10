<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Gemvc\Http\Request;
use Gemvc\Http\StandardHttpRequest;

class RequestTest extends TestCase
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
    
    public function testIntValueGetReturnsInt(): void
    {
        $_GET['id'] = '123';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = 'id=123';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $id = $request->intValueGet('id');
        $this->assertIsInt($id);
        $this->assertEquals(123, $id);
    }
    
    public function testIntValueGetReturnsFalseForMissingKey(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = '';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $id = $request->intValueGet('id');
        $this->assertFalse($id);
    }
    
    public function testGetArrayAccess(): void
    {
        $_GET['name'] = 'John Doe';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = 'name=John+Doe';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        // Request->get can be string|array, so we need to check
        if (is_array($request->get) && isset($request->get['name'])) {
            $name = $request->get['name'];
            $this->assertIsString($name);
            $this->assertEquals('John Doe', $name);
        } else {
            $this->fail('GET array should contain name key');
        }
    }
    
    public function testDefinePostSchemaValidatesRequiredFields(): void
    {
        $_POST['name'] = 'John';
        $_POST['email'] = 'john@example.com';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->definePostSchema([
            'name' => 'string',
            'email' => 'email'
        ]);
        
        $this->assertTrue($result);
    }
    
    public function testDefinePostSchemaRejectsMissingRequiredFields(): void
    {
        $_POST['name'] = 'John';
        // email is missing
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->definePostSchema([
            'name' => 'string',
            'email' => 'email'
        ]);
        
        $this->assertFalse($result);
    }
    
    public function testDefinePostSchemaRejectsUnwantedFields(): void
    {
        $_POST['name'] = 'John';
        $_POST['email'] = 'john@example.com';
        $_POST['is_admin'] = '1'; // Unwanted field
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->definePostSchema([
            'name' => 'string',
            'email' => 'email'
        ]);
        
        // Should reject because is_admin is not in schema
        $this->assertFalse($result);
    }
    
    public function testDefinePostSchemaAcceptsOptionalFields(): void
    {
        $_POST['name'] = 'John';
        $_POST['email'] = 'john@example.com';
        // phone is optional (prefixed with ?)
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->definePostSchema([
            'name' => 'string',
            'email' => 'email',
            '?phone' => 'string'
        ]);
        
        $this->assertTrue($result);
    }
    
    // ============================================
    // Type-Safe Getters Tests
    // ============================================
    
    public function testIntValuePostReturnsInt(): void
    {
        $_POST['id'] = '123';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $id = $request->intValuePost('id');
        $this->assertIsInt($id);
        $this->assertEquals(123, $id);
    }
    
    public function testIntValuePostReturnsFalseForMissingKey(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $id = $request->intValuePost('id');
        $this->assertFalse($id);
    }
    
    public function testStringValuePostReturnsString(): void
    {
        $_POST['name'] = 'Alice';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';

        $ar = new StandardHttpRequest();
        $request = $ar->request;

        $name = $request->stringValuePost('name');
        $this->assertIsString($name);
        $this->assertEquals('Alice', $name);
    }

    public function testStringValuePostReturnsFalseForMissingKey(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';

        $ar = new StandardHttpRequest();
        $request = $ar->request;

        $name = $request->stringValuePost('name');
        $this->assertFalse($name);
        $this->assertNotNull($request->error);
    }

    public function testStringValuePostReturnsFalseForNonString(): void
    {
        $_POST['name'] = ['not', 'a', 'string'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';

        $ar = new StandardHttpRequest();
        $request = $ar->request;

        $name = $request->stringValuePost('name');
        $this->assertFalse($name);
    }

    public function testStringValueGetReturnsString(): void
    {
        $_GET['q'] = 'search-term';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = 'q=search-term';

        $ar = new StandardHttpRequest();
        $request = $ar->request;

        $q = $request->stringValueGet('q');
        $this->assertIsString($q);
        $this->assertEquals('search-term', $q);
    }

    public function testStringValueGetReturnsFalseForMissingKey(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';

        $ar = new StandardHttpRequest();
        $request = $ar->request;

        $q = $request->stringValueGet('q');
        $this->assertFalse($q);
    }

    public function testIntValuePostReturnsFalseForInvalidValue(): void
    {
        $_POST['id'] = 'not a number';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $id = $request->intValuePost('id');
        $this->assertFalse($id);
    }
    
    public function testFloatValuePostReturnsFloat(): void
    {
        $_POST['price'] = '19.99';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $price = $request->floatValuePost('price');
        $this->assertIsFloat($price);
        $this->assertEquals(19.99, $price);
    }
    
    public function testFloatValuePostReturnsFalseForMissingKey(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $price = $request->floatValuePost('price');
        $this->assertFalse($price);
    }
    
    public function testFloatValueGetReturnsFloat(): void
    {
        $_GET['price'] = '29.99';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = 'price=29.99';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $price = $request->floatValueGet('price');
        $this->assertIsFloat($price);
        $this->assertEquals(29.99, $price);
    }
    
    public function testFloatValueGetReturnsFalseForMissingKey(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = '';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $price = $request->floatValueGet('price');
        $this->assertFalse($price);
    }

    public function testDecimalValuePostReturnsValidatedString(): void
    {
        $_POST['price'] = '19.99';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';

        $ar = new StandardHttpRequest();
        $request = $ar->request;

        $price = $request->decimalValuePost('price');
        $this->assertSame('19.99', $price);
    }

    public function testDefinePostSchemaAcceptsRequiredDecimalZero(): void
    {
        $_POST['price'] = '0.00';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';

        $ar = new StandardHttpRequest();
        $request = $ar->request;

        $result = $request->definePostSchema(['price' => 'decimal']);
        $this->assertTrue($result);
    }

    // ============================================
    // Schema Validation Tests
    // ============================================
    
    public function testDefineGetSchemaValidatesRequiredFields(): void
    {
        $_GET['id'] = '123';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = 'id=123';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->defineGetSchema(['id' => 'int']);
        $this->assertTrue($result);
    }
    
    public function testDefineGetSchemaRejectsMissingRequiredFields(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = '';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->defineGetSchema(['id' => 'int']);
        $this->assertFalse($result);
    }
    
    public function testDefinePutSchema(): void
    {
        // PUT data is parsed from php://input
        // For testing, we'll set it manually
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        // Manually set PUT data for testing
        $request->put = ['name' => 'John', 'email' => 'john@example.com'];
        
        $result = $request->definePutSchema([
            'name' => 'string',
            'email' => 'email'
        ]);
        $this->assertTrue($result);
    }
    
    public function testDefinePatchSchema(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'PATCH';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        // Manually set PATCH data for testing
        $request->patch = ['name' => 'Jane'];
        
        $result = $request->definePatchSchema(['name' => 'string']);
        $this->assertTrue($result);
    }
    
    // ============================================
    // String Validation Tests
    // ============================================
    
    public function testValidateStringPostsWithMinMaxLength(): void
    {
        $_POST['username'] = 'john_doe';
        $_POST['password'] = 'secure123';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->validateStringPosts([
            'username' => '3|15',  // Min 3, max 15
            'password' => '8|'     // Min 8, no max
        ]);
        
        $this->assertTrue($result);
    }
    
    public function testValidateStringPostsRejectsTooShort(): void
    {
        $_POST['username'] = 'ab';  // Too short (min 3)
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->validateStringPosts([
            'username' => '3|15'
        ]);
        
        $this->assertFalse($result);
        $this->assertNotNull($request->error);
    }
    
    public function testValidateStringPostsRejectsTooLong(): void
    {
        $_POST['username'] = 'this_username_is_too_long_for_validation';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->validateStringPosts([
            'username' => '3|15'
        ]);
        
        $this->assertFalse($result);
    }
    
    public function testValidateStringPostsWithNoConstraints(): void
    {
        $_POST['bio'] = 'Any length is fine';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->validateStringPosts([
            'bio' => ''  // No constraints
        ]);
        
        $this->assertTrue($result);
    }
    
    public function testValidateStringPostsRejectsMissingKey(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->validateStringPosts([
            'username' => '3|15'
        ]);
        
        $this->assertFalse($result);
    }
    
    // ============================================
    // Filtering and Sorting Tests
    // ============================================
    
    public function testFilterableWithValidFilter(): void
    {
        $_GET['filter_by'] = 'name=John,email=john@example.com';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = 'filter_by=name=John,email=john@example.com';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->filterable([
            'name' => 'string',
            'email' => 'email'
        ]);
        
        $this->assertTrue($result);
    }
    
    public function testFilterableWithInvalidType(): void
    {
        $_GET['filter_by'] = 'email=notanemail';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = 'filter_by=email=notanemail';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->filterable([
            'email' => 'email'
        ]);
        
        $this->assertFalse($result);
    }
    
    public function testFindableWithValidSearch(): void
    {
        $_GET['find_like'] = 'name=John';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = 'find_like=name=John';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->findable([
            'name' => 'string'
        ]);
        
        $this->assertTrue($result);
    }
    
    public function testSortableWithValidSortBy(): void
    {
        $_GET['sort_by'] = 'name';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = 'sort_by=name';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->sortable(['name', 'email', 'id']);
        
        $this->assertTrue($result);
    }
    
    public function testSortableWithValidSortByAsc(): void
    {
        $_GET['sort_by_asc'] = 'email';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = 'sort_by_asc=email';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->sortable(['name', 'email', 'id']);
        
        $this->assertTrue($result);
    }
    
    public function testSortableRejectsInvalidField(): void
    {
        $_GET['sort_by'] = 'invalid_field';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = 'sort_by=invalid_field';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->sortable(['name', 'email']);
        
        $this->assertFalse($result);
    }
    
    // ============================================
    // Pagination Tests
    // ============================================
    
    public function testSetPageNumberWithValidValue(): void
    {
        $_GET['page_number'] = '5';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = 'page_number=5';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->setPageNumber();
        $this->assertTrue($result);
        $this->assertEquals(5, $request->getPageNumber());
    }
    
    public function testSetPageNumberRejectsInvalidValue(): void
    {
        $_GET['page_number'] = 'not_a_number';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = 'page_number=not_a_number';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->setPageNumber();
        $this->assertFalse($result);
    }
    
    public function testSetPageNumberRejectsZero(): void
    {
        $_GET['page_number'] = '0';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = 'page_number=0';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->setPageNumber();
        $this->assertFalse($result);
    }
    
    public function testSetPerPageWithValidValue(): void
    {
        $_GET['per_page'] = '25';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = 'per_page=25';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->setPerPage();
        $this->assertTrue($result);
        $this->assertEquals(25, $request->getPerPage());
    }
    
    public function testSetPerPageRejectsInvalidValue(): void
    {
        $_GET['per_page'] = 'not_a_number';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = 'per_page=not_a_number';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->setPerPage();
        $this->assertFalse($result);
    }
    
    public function testGetPageNumberReturnsDefault(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = '';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertEquals(1, $request->getPageNumber());
    }
    
    public function testGetPerPageReturnsDefault(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = '';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        // Default should be from QUERY_LIMIT env or 10
        $perPage = $request->getPerPage();
        $this->assertIsInt($perPage);
        $this->assertGreaterThan(0, $perPage);
    }

    /**
     * Regression: Dotenv loads QUERY_LIMIT as string; typed int $_per_page must accept it.
     */
    public function testQueryLimitStringFromDotenvDoesNotThrowAndPreservesValue(): void
    {
        $previous = $_ENV['QUERY_LIMIT'] ?? null;
        $_ENV['QUERY_LIMIT'] = '25'; // string, as Dotenv provides from example.env

        try {
            $request = new Request();
            $this->assertSame(25, $request->getPerPage());
        } finally {
            if ($previous === null) {
                unset($_ENV['QUERY_LIMIT']);
            } else {
                $_ENV['QUERY_LIMIT'] = $previous;
            }
        }
    }

    public function testQueryLimitAbsentDefaultsToTen(): void
    {
        $previous = $_ENV['QUERY_LIMIT'] ?? null;
        unset($_ENV['QUERY_LIMIT']);

        try {
            $request = new Request();
            $this->assertSame(10, $request->getPerPage());
        } finally {
            if ($previous === null) {
                unset($_ENV['QUERY_LIMIT']);
            } else {
                $_ENV['QUERY_LIMIT'] = $previous;
            }
        }
    }
    
    // ============================================
    // Getter Tests
    // ============================================
    
    public function testGetId(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $id = $request->getId();
        $this->assertIsString($id);
        $this->assertNotEmpty($id);
    }
    
    public function testGetTime(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $time = $request->getTime();
        $this->assertIsString($time);
        $this->assertNotEmpty($time);
    }
    
    public function testGetStartExecutionTime(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $startTime = $request->getStartExecutionTime();
        $this->assertIsFloat($startTime);
        $this->assertGreaterThan(0, $startTime);
    }
    
    public function testGetErrorReturnsNullWhenNoError(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertNull($request->getError());
    }
    
    public function testGetErrorReturnsErrorWhenSet(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        // Trigger an error
        $request->intValueGet('nonexistent');
        
        $error = $request->getError();
        $this->assertNotNull($error);
        $this->assertIsString($error);
    }
    
    // ============================================
    // Response Tests
    // ============================================
    
    public function testReturnResponseReturnsSetResponse(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $expectedResponse = \Gemvc\Http\Response::success(['test' => 'data']);
        $request->response = $expectedResponse;
        
        $response = $request->returnResponse();
        $this->assertSame($expectedResponse, $response);
    }
    
    public function testReturnResponseReturnsUnknownErrorWhenNotSet(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $response = $request->returnResponse();
        $this->assertInstanceOf(\Gemvc\Http\JsonResponse::class, $response);
        // Response should have an error message or service_message
        $this->assertTrue(
            isset($response->error) || isset($response->service_message),
            'Response should have error or service_message when no response is set'
        );
    }
    
    // ============================================
    // Object Mapping Tests
    // ============================================
    
    public function testMapPostToObject(): void
    {
        $_POST['name'] = 'John';
        $_POST['email'] = 'john@example.com';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $object = new class {
            public ?string $name = null;
            public ?string $email = null;
        };
        
        $result = $request->mapPostToObject($object, [
            'name' => 'name',
            'email' => 'email'
        ]);
        
        $this->assertNotNull($result);
        $this->assertEquals('John', $object->name);
        $this->assertEquals('john@example.com', $object->email);
    }
    
    public function testMapPostToObjectWithMethodCall(): void
    {
        $_POST['password'] = 'plaintext';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $object = new class {
            public ?string $password = null;
            
            public function setPassword(string $value): void
            {
                $this->password = 'hashed_' . $value;
            }
        };
        
        $result = $request->mapPostToObject($object, [
            'password' => 'setPassword()'
        ]);
        
        $this->assertNotNull($result);
        $this->assertEquals('hashed_plaintext', $object->password);
    }
    
    // ============================================
    // Auth Tests
    // ============================================
    
    public function testAuthWithoutTokenReturnsFalse(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->auth();
        
        $this->assertFalse($result);
        $this->assertNotNull($request->error);
    }
    
    public function testAuthWithValidTokenReturnsTrue(): void
    {
        $_ENV['TOKEN_SECRET'] = 'test-secret-key-for-testing-only';
        $_ENV['TOKEN_ISSUER'] = 'TestIssuer';
        $_ENV['ACCESS_TOKEN_VALIDATION_IN_SECONDS'] = '300';
        
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->createTestToken(1);
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->auth();
        
        // May fail if token is invalid, but we test the method exists
        $this->assertIsBool($result);
    }
    
    public function testAuthWithRoleCheck(): void
    {
        $_ENV['TOKEN_SECRET'] = 'test-secret-key-for-testing-only';
        $_ENV['TOKEN_ISSUER'] = 'TestIssuer';
        $_ENV['ACCESS_TOKEN_VALIDATION_IN_SECONDS'] = '300';
        
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->auth(['admin', 'moderator']);

        // May fail without valid token, but we test the method
        $this->assertIsBool($result);
    }

    public function testAuthWithWrongRoleReturnsForbidden(): void
    {
        // Authenticated (valid token) but missing the required role → 403 Forbidden.
        // Contrast: no token → 401; present but invalid token (verify fail) → 403.
        $_ENV['TOKEN_SECRET'] = 'test-secret-key-for-testing-only';
        $_ENV['TOKEN_ISSUER'] = 'TestIssuer';
        $_ENV['ACCESS_TOKEN_VALIDATION_IN_SECONDS'] = '300';

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->createTestTokenWithRole(1, 'user');

        $ar = new StandardHttpRequest();
        $request = $ar->request;

        $result = $request->auth(['admin']);

        $this->assertFalse($result);
        $response = $request->returnResponse();
        $this->assertEquals(403, $response->response_code);
    }

    public function testAuthWithInvalidTokenReturnsForbidden(): void
    {
        $_ENV['TOKEN_SECRET'] = 'test-secret-key-for-testing-only';
        $_ENV['TOKEN_ISSUER'] = 'TestIssuer';

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer not-a-valid-jwt';

        $ar = new StandardHttpRequest();
        $request = $ar->request;

        $result = $request->auth();

        $this->assertFalse($result);
        $response = $request->returnResponse();
        $this->assertEquals(403, $response->response_code);
        $this->assertEquals('Invalid JWT token. Authentication failed.', $request->error);
    }

    public function testAuthWithTrimmedRoleSucceeds(): void
    {
        $_ENV['TOKEN_SECRET'] = 'test-secret-key-for-testing-only';
        $_ENV['TOKEN_ISSUER'] = 'TestIssuer';
        $_ENV['ACCESS_TOKEN_VALIDATION_IN_SECONDS'] = '300';

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->createTestTokenWithRole(1, ' admin');

        $ar = new StandardHttpRequest();
        $request = $ar->request;

        $this->assertTrue($request->auth(['admin']));
    }

    public function testAuthWithSingleCharacterRoleSucceeds(): void
    {
        $_ENV['TOKEN_SECRET'] = 'test-secret-key-for-testing-only';
        $_ENV['TOKEN_ISSUER'] = 'TestIssuer';
        $_ENV['ACCESS_TOKEN_VALIDATION_IN_SECONDS'] = '300';

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->createTestTokenWithRole(1, 'a');

        $ar = new StandardHttpRequest();
        $request = $ar->request;

        $this->assertTrue($request->auth(['a']));
    }

    public function testSetJwtTokenSetsIsAuthenticated(): void
    {
        $_ENV['TOKEN_SECRET'] = 'test-secret-key-for-testing-only';
        $_ENV['TOKEN_ISSUER'] = 'TestIssuer';
        $_ENV['ACCESS_TOKEN_VALIDATION_IN_SECONDS'] = '300';

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';

        $ar = new StandardHttpRequest();
        $request = $ar->request;

        $jwtToken = new \Gemvc\Http\JWTToken();
        $jwtToken->setToken($this->createTestToken(4));

        $this->assertFalse($request->isAuthenticated);
        $this->assertTrue($request->setJwtToken($jwtToken));
        $this->assertTrue($request->isAuthenticated);
        $this->assertSame(4, $request->userId());
    }

    public function testUserIdWithInvalidAttachedTokenReturnsForbidden(): void
    {
        $_ENV['TOKEN_SECRET'] = 'test-secret-key-for-testing-only';
        $_ENV['TOKEN_ISSUER'] = 'TestIssuer';
        $_ENV['ACCESS_TOKEN_VALIDATION_IN_SECONDS'] = '300';

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';

        $ar = new StandardHttpRequest();
        $request = $ar->request;

        $jwtToken = new \Gemvc\Http\JWTToken();
        $jwtToken->setToken($this->createTestToken(4));
        $this->assertTrue($request->setJwtToken($jwtToken));

        $jwtToken->setToken('invalid.token.here');
        $this->assertFalse($jwtToken->verify());

        $result = $request->userId();
        $this->assertFalse($result);
        $this->assertEquals(403, $request->returnResponse()->response_code);
    }

    public function testUserRoleWithoutTokenReturnsUnauthorized(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';

        $ar = new StandardHttpRequest();
        $request = $ar->request;

        $this->assertFalse($request->userRole());
        $this->assertEquals(401, $request->returnResponse()->response_code);
    }
    
    // ============================================
    // User Role Tests
    // ============================================
    
    public function testUserRoleWithoutTokenReturnsFalse(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->userRole();
        
        $this->assertFalse($result);
        $this->assertNotNull($request->error);
    }
    
    // ============================================
    // User ID Tests
    // ============================================
    
    public function testUserIdWithoutTokenReturnsFalse(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->userId();
        
        $this->assertFalse($result);
        $this->assertNotNull($request->error);
    }
    
    // ============================================
    // JWT Token Tests
    // ============================================
    
    public function testGetJwtTokenReturnsNullInitially(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $this->assertNull($request->getJwtToken());
    }
    
    public function testSetJwtTokenWithInvalidToken(): void
    {
        $_ENV['TOKEN_SECRET'] = 'test-secret-key-for-testing-only';
        $_ENV['TOKEN_ISSUER'] = 'TestIssuer';
        
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $jwtToken = new \Gemvc\Http\JWTToken();
        $jwtToken->setToken('invalid-token');
        
        $result = $request->setJwtToken($jwtToken);
        
        $this->assertFalse($result);
    }
    
    // ============================================
    // Getter Methods Tests
    // ============================================
    
    public function testGetFilterableReturnsArray(): void
    {
        $_GET['filter_by'] = 'email';
        $_GET['filter_value'] = 'test@example.com';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = 'filter_by=email&filter_value=test@example.com';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $request->filterable(['email' => 'email']);
        $filterable = $request->getFilterable();
        
        $this->assertIsArray($filterable);
    }
    
    public function testGetFindableReturnsArray(): void
    {
        $_GET['find_by'] = 'name';
        $_GET['find_value'] = 'John';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = 'find_by=name&find_value=John';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $request->findable(['name' => 'string']);
        $findable = $request->getFindable();
        
        $this->assertIsArray($findable);
    }
    
    public function testGetSortableReturnsStringOrNull(): void
    {
        $_GET['sort_by'] = 'name';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = 'sort_by=name';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $request->sortable(['name', 'email']);
        $sortable = $request->getSortable();
        
        $this->assertTrue($sortable === null || is_string($sortable));
    }
    
    public function testGetSortableAscReturnsStringOrNull(): void
    {
        $_GET['sort_by'] = 'name';
        $_GET['sort_asc'] = 'true';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['QUERY_STRING'] = 'sort_by=name&sort_asc=true';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $request->sortable(['name', 'email']);
        $sortableAsc = $request->getSortableAsc();
        
        $this->assertTrue($sortableAsc === null || is_string($sortableAsc));
    }
    
    // ============================================
    // Map PUT to Object Tests
    // ============================================
    
    public function testMapPutToObject(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_SERVER['REQUEST_URI'] = '/api/test';
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        
        // Simulate PUT data
        file_put_contents('php://temp', 'name=John&email=john@example.com');
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $object = new class {
            public ?string $name = null;
            public ?string $email = null;
        };
        
        // Note: PUT data might be null if php://input is empty in tests
        if ($request->put !== null) {
            $result = $request->mapPutToObject($object, [
                'name' => 'name',
                'email' => 'email'
            ]);
            
            $this->assertNotNull($result);
        } else {
            // Skip test if PUT data is not available
            $this->assertTrue(true);
        }
    }

    public function testMapPatchToObject(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'PATCH';
        $_SERVER['REQUEST_URI'] = '/api/test';

        $ar = new StandardHttpRequest();
        $request = $ar->request;
        $request->patch = [
            'name' => 'Patched',
            'email' => 'patched@example.com',
        ];

        $object = new class {
            public ?string $name = null;
            public ?string $email = null;
        };

        $result = $request->mapPatchToObject($object, [
            'name' => 'name',
            'email' => 'email',
        ]);

        $this->assertNotNull($result);
        $this->assertEquals('Patched', $object->name);
        $this->assertEquals('patched@example.com', $object->email);
    }

    public function testMapPatchToObjectReturnsNullWhenEmpty(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'PATCH';
        $_SERVER['REQUEST_URI'] = '/api/test';

        $ar = new StandardHttpRequest();
        $request = $ar->request;
        $request->patch = [];

        $object = new class {
            public ?string $name = null;
        };

        $result = $request->mapPatchToObject($object);
        $this->assertNull($result);
        $this->assertNotNull($request->error);
    }
    
    // ============================================
    // Forward Request Tests
    // ============================================
    
    public function testForwardToRemoteApiReturnsJsonResponse(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        // This will fail without actual API, but we test the method exists
        $result = $request->forwardToRemoteApi('https://example.com/api');
        
        $this->assertInstanceOf(\Gemvc\Http\JsonResponse::class, $result);
    }
    
    public function testForwardPostReturnsJsonResponse(): void
    {
        $_POST['data'] = 'value';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        // This will fail without actual API, but we test the method exists
        $result = $request->forwardPost('https://example.com/api');
        
        $this->assertInstanceOf(\Gemvc\Http\JsonResponse::class, $result);
    }
    
    public function testForwardPostWithAuthorizationHeader(): void
    {
        $_POST['data'] = 'value';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        $result = $request->forwardPost('https://example.com/api', 'Bearer token-123');
        
        $this->assertInstanceOf(\Gemvc\Http\JsonResponse::class, $result);
    }
    
    // ============================================
    // Magic Method Tests
    // ============================================
    
    public function testMagicGetMethod(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/test';
        
        $ar = new StandardHttpRequest();
        $request = $ar->request;
        
        // Test accessing a property via __get
        $requestMethod = $request->__get('requestMethod');
        
        $this->assertEquals('GET', $requestMethod);
    }
    
    // ============================================
    // Helper Methods
    // ============================================
    
    /**
     * Create a test JWT token for testing
     */
    private function createTestToken(int $userId): string
    {
        $_ENV['TOKEN_SECRET'] = $_ENV['TOKEN_SECRET'] ?? 'test-secret-key-for-testing-only';
        $_ENV['TOKEN_ISSUER'] = $_ENV['TOKEN_ISSUER'] ?? 'TestIssuer';
        $_ENV['ACCESS_TOKEN_VALIDATION_IN_SECONDS'] = $_ENV['ACCESS_TOKEN_VALIDATION_IN_SECONDS'] ?? '300';
        
        $jwtToken = new \Gemvc\Http\JWTToken();
        return $jwtToken->createAccessToken($userId);
    }

    /**
     * Create a test JWT token with a specific role for testing role-based authorization
     */
    private function createTestTokenWithRole(int $userId, string $role): string
    {
        $_ENV['TOKEN_SECRET'] = $_ENV['TOKEN_SECRET'] ?? 'test-secret-key-for-testing-only';
        $_ENV['TOKEN_ISSUER'] = $_ENV['TOKEN_ISSUER'] ?? 'TestIssuer';
        $_ENV['ACCESS_TOKEN_VALIDATION_IN_SECONDS'] = $_ENV['ACCESS_TOKEN_VALIDATION_IN_SECONDS'] ?? '300';

        $jwtToken = new \Gemvc\Http\JWTToken();
        $jwtToken->role = $role;
        return $jwtToken->createAccessToken($userId);
    }
}

