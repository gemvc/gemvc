<?php

declare(strict_types=1);

namespace Gemvc\Http\Components;

use Gemvc\Helper\TypeChecker;

/**
 * Typed GET/POST scalar and decimal value accessor trait for {@see \Gemvc\Http\Request}.
 *
 * Extracted from Request to follow Single Responsibility Principle with zero overhead.
 */
trait RequestValueAccessorsTrait
{
    public function intValuePost(string $key): int|false
    {
        if (!isset($this->post[$key]) || empty($this->post[$key]) || !is_numeric($this->post[$key])) {
            return $this->setErrorResponse(["Post parameter '$key' is required and must be of type integer"], 400);
        }
        return (int) $this->post[$key];
    }

    public function floatValuePost(string $key): float|false
    {
        if (!isset($this->post[$key]) || empty($this->post[$key]) || !is_numeric($this->post[$key])) {
            return $this->setErrorResponse(["Post parameter '$key' is required and must be of type float"], 400);
        }
        return (float) $this->post[$key];
    }

    public function intValueGet(string $key): int|false
    {
        if (!isset($this->get[$key]) || empty($this->get[$key]) || !is_numeric($this->get[$key])) {
            return $this->setErrorResponse(["Get parameter '$key' is required and must be of type integer"], 400);
        }
        return (int) $this->get[$key];
    }

    public function floatValueGet(string $key): float|false
    {
        if (!isset($this->get[$key]) || empty($this->get[$key]) || !is_numeric($this->get[$key])) {
            return $this->setErrorResponse(["Get parameter '$key' is required and must be of type float"], 400);
        }
        return (float) $this->get[$key];
    }

    /**
     * Returns a required POST string. Sets `$this->response` (400) and returns false on failure.
     */
    public function stringValuePost(string $key): string|false
    {
        if (!isset($this->post[$key]) || !TypeChecker::check('string', $this->post[$key])) {
            return $this->setErrorResponse(["Post parameter '$key' is required and must be of type string"], 400);
        }
        /** @var string $value */
        $value = $this->post[$key];
        return $value;
    }

    /**
     * Returns a required GET string. Sets `$this->response` (400) and returns false on failure.
     */
    public function stringValueGet(string $key): string|false
    {
        if (!is_array($this->get) || !isset($this->get[$key]) || !TypeChecker::check('string', $this->get[$key])) {
            return $this->setErrorResponse(["Get parameter '$key' is required and must be of type string"], 400);
        }
        /** @var string $value */
        $value = $this->get[$key];
        return $value;
    }

    /**
     * Returns a validated decimal string (fixed precision). Validation via gemvc/helper TypeChecker.
     *
     * @param string $type Schema type, e.g. decimal or decimal:12,4
     */
    public function decimalValuePost(string $key, string $type = 'decimal'): string|false
    {
        if (!isset($this->post[$key])) {
            return $this->setErrorResponse(["Post parameter '$key' is required and must be of type decimal"], 400);
        }

        if (!TypeChecker::check($type, $this->post[$key])) {
            return $this->setErrorResponse(["Post parameter '$key' is required and must be of type decimal"], 400);
        }

        $normalized = $this->decimalValueToString($this->post[$key]);
        if ($normalized === false) {
            return $this->setErrorResponse(["Post parameter '$key' is required and must be of type decimal"], 400);
        }

        return $normalized;
    }

    /**
     * @param string $type Schema type, e.g. decimal or decimal:12,4
     */
    public function decimalValueGet(string $key, string $type = 'decimal'): string|false
    {
        if (!isset($this->get[$key])) {
            return $this->setErrorResponse(["Get parameter '$key' is required and must be of type decimal"], 400);
        }

        $value = $this->get[$key];
        if (is_array($value)) {
            return $this->setErrorResponse(["Get parameter '$key' is required and must be of type decimal"], 400);
        }

        if (!TypeChecker::check($type, $value)) {
            return $this->setErrorResponse(["Get parameter '$key' is required and must be of type decimal"], 400);
        }

        $normalized = $this->decimalValueToString($value);
        if ($normalized === false) {
            return $this->setErrorResponse(["Get parameter '$key' is required and must be of type decimal"], 400);
        }

        return $normalized;
    }

    private function decimalValueToString(mixed $value): string|false
    {
        return RequestSchemaValidator::decimalValueToString($value);
    }
}
