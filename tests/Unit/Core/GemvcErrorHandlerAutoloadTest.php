<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use Gemvc\Core\GEMVCErrorHandler;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Linux (case-sensitive) PSR-4 requires basename to match the class name.
 */
final class GemvcErrorHandlerAutoloadTest extends TestCase
{
    public function testErrorHandlerFileBasenameMatchesClassName(): void
    {
        $this->assertTrue(class_exists(GEMVCErrorHandler::class));
        $file = (new ReflectionClass(GEMVCErrorHandler::class))->getFileName();
        $this->assertIsString($file);
        $this->assertSame('GEMVCErrorHandler.php', basename($file));
    }
}
