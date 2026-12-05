<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use Gemvc\Core\Documentation\ParameterValidator;
use PHPUnit\Framework\TestCase;

class ParameterValidatorTest extends TestCase
{
    public function testParametersKeepNamedValidEntriesAndTheirMetadata(): void
    {
        $valid = ['type' => 'string', 'required' => false, 'description' => 'Display name'];
        $method = ['parameters' => [
            'name' => $valid,
            'invalid' => ['type' => 'string', 'required' => 'yes'],
            'missing' => ['type' => 'string'],
            0 => $valid,
        ]];
        $this->assertSame(['name' => $valid], (new ParameterValidator())->getParameters($method, 'parameters'));
    }
}
