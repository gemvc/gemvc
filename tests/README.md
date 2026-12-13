# GEMVC Test Suite

This directory contains the PHPUnit test suite for the GEMVC framework.

## 📁 Test Structure

```
tests/
├── Unit/                          # Unit tests (70%)
│   ├── Core/                      # Core framework tests
│   │   ├── SecurityManagerTest.php
│   │   └── RateLimiterTest.php
│   ├── Database/                  # ORM / migrate / dialects
│   │   ├── ViewTableTest.php      # ViewTable, ViewGenerator, --all order
│   │   ├── SchemaGeneratorTest.php
│   │   ├── SqliteIntegrationTest.php
│   │   └── Dialect/
│   └── Http/                      # HTTP layer tests
│       ├── ApacheRequestTest.php
│       ├── RequestTest.php
│       ├── ResponseTest.php
│       └── JWTTokenTest.php
│
├── Integration/                   # Integration tests (25%)
│   └── Security/                  # Security integration tests
│       └── InputSanitizationTest.php
│
├── Helpers/                       # Test helpers
│   ├── DatabaseTestCase.php
│   └── ApiTestCase.php
│
└── bootstrap.php                  # Test bootstrap
```

## 🚀 Running Tests

### Run All Tests
```bash
vendor/bin/phpunit
```

### Run Specific Test Suite
```bash
# Unit tests only
vendor/bin/phpunit tests/Unit

# Integration tests only
vendor/bin/phpunit tests/Integration

# Database tests
vendor/bin/phpunit tests/Unit/Database
vendor/bin/phpunit tests/Unit/Database/ViewTableTest.php
```

### Run Specific Test Class
```bash
vendor/bin/phpunit tests/Unit/Http/ApacheRequestTest.php
```

### Run with Coverage
```bash
vendor/bin/phpunit --coverage-html coverage/html
```

## ✅ PHPStan Validation

### Check Framework Code (Level 9)
```bash
composer phpstan
# or directly:
vendor/bin/phpstan analyse -c phpstan.neon --memory-limit=512M
```

## 📊 Test Coverage

The suite is larger than the tree sketch above (`tests/Unit/CLI/`, OpenSwoole parse-failure, APM driver name, and more). Known limits for library **5.22.4**: live OpenSwoole was not run; two pre-existing PHPUnit failures are recorded in `.cursor/improvements/README.md`.

Coverage themes:

### ✅ Completed
- **Security & Normalization**: REST-safe input normalization & null-byte stripping, CRLF header sanitization, path protection (`SecurityManager`), family trust (`InternalTrust`)
- **HTTP Layer**: `StandardHttpRequest` (and deprecated `ApacheRequest`), `Request`, `Response`/`JsonResponse`, `JWTToken`, `TokenVerifier*` (HS256/RS256), `ServiceCall`
- **Core Framework**: `HttpKernel`, `RouteResolver`, `ApiRequestDispatcher`, `ResponseEmitterInterface` (`ClassicResponseEmitter`/`SwooleResponseEmitter`), `ApiService`, `ProtectedApiService`, `ApiServiceSharedTrait`, `Controller`, `RateLimiter`, `GraphQlRunner`
- **Database**: `Table`, `ViewTable`, `ViewGenerator`, `QueryBuilder`, `Schema`, `SchemaGenerator`, `UniversalQueryExecuter` (`connection-contracts ^2.0`), `forUpdate()`, multi-DB dialects (`mysql`/`pgsql`/`sqlite`), `DatabaseBugFixesTest`
- **CLI**: `AbstractInit`, `InitSwoole`, `DbConnect` (codegen tests live in `gemvc/cli-dev`)

## 🧪 Test Examples

### REST-Safe Input Normalization Test Example
```php
public function testRestPostPayloadIntegrityAndNullByteStripping(): void
{
    $_POST['name'] = "  AT&T <tag>\0  ";
    $adapter = new StandardHttpRequest();
    $request = $adapter->request;

    // REST payload characters (<, >, &) are preserved; NUL bytes and outer whitespace are stripped
    $this->assertSame('AT&T <tag>', $request->post['name']);
}
```

### JWT Test Example
```php
public function testCreateAccessToken(): void
{
    $token = $this->jwtToken->createAccessToken(123);
    $this->assertIsString($token);
    $this->assertEquals('access', $this->jwtToken->type);
}
```

## 📝 Writing New Tests

### Test Naming Convention
- Use descriptive names: `testRestPostPayloadIntegrityAndNullByteStripping()`
- Follow pattern: `test[What][When][Expected]()`

### Type Safety
- Always use `declare(strict_types=1);`
- Add full type hints to all methods
- Use PHPDoc for complex types: `@param array<string, mixed>`

### Test Structure
```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use PHPUnit\Framework\TestCase;

class MyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Setup
    }
    
    public function testSomething(): void
    {
        // Arrange
        // Act
        // Assert
    }
}
```

## 🔍 Test Helpers

### DatabaseTestCase
Base class for database-related tests with in-memory SQLite:
```php
use Tests\Helpers\DatabaseTestCase;

class MyDatabaseTest extends DatabaseTestCase
{
    // Has access to $this->pdo
}
```

### ApiTestCase
Base class for API-related tests:
```php
use Tests\Helpers\ApiTestCase;

class MyApiTest extends ApiTestCase
{
    protected function createMockRequest(array $post = []): Request
    {
        return parent::createMockRequest($post);
    }
}
```

## 🎯 Ongoing Areas

- End-to-end integration tests for multi-runtime workflows (FrankenPHP worker & OpenSwoole)
- Expanded authentication & custom `TokenVerifierInterface` flows

## 📚 Resources

- [PHPUnit Documentation](https://phpunit.de/documentation.html)
- [PHPStan Documentation](https://phpstan.org/)

