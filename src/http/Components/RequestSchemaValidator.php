<?php

declare(strict_types=1);

namespace Gemvc\Http\Components;

use Gemvc\Helper\TypeChecker;

/**
 * Stateless schema and string-length validator backing {@see \Gemvc\Http\Request}.
 *
 * @internal
 */
final class RequestSchemaValidator
{
    /**
     * Validate a request payload (`post`, `get`, `put`, `patch`) against a schema map.
     *
     * @param array<string> $schemaDefinition Field => TypeChecker type (`?field` = optional)
     * @return array{errors: list<string>, status: int} Empty errors means valid
     */
    public static function validateSchema(mixed $target, array $schemaDefinition, string $dataSource): array
    {
        if (!is_array($target)) {
            return ['errors' => ["There is no {$dataSource} data"], 'status' => 422];
        }

        $required = [];
        $optional = [];
        $allFields = [];

        foreach ($schemaDefinition as $fieldKey => $fieldType) {
            if (substr((string) $fieldKey, 0, 1) === '?') {
                $fieldName = ltrim((string) $fieldKey, '?');
                $optional[$fieldName] = $fieldType;
                $allFields[$fieldName] = $fieldType;
            } else {
                $required[$fieldKey] = $fieldType;
                $allFields[$fieldKey] = $fieldType;
            }
        }

        // Step 1: Reject unlisted fields (mass-assignment protection)
        $errors = [];
        foreach ($target as $fieldName => $fieldValue) {
            if (!array_key_exists($fieldName, $allFields)) {
                $errors[] = "Unwanted {$dataSource} field: {$fieldName}";
            }
        }
        if ($errors !== []) {
            return ['errors' => $errors, 'status' => 400];
        }

        // Step 2: Verify required fields exist and are non-empty
        foreach ($required as $fieldName => $fieldType) {
            if (!array_key_exists($fieldName, $target) || self::isMissingRequiredValue($target[$fieldName], $fieldType)) {
                $errors[] = "Missing required field: {$fieldName}";
            }
        }
        if ($errors !== []) {
            return ['errors' => $errors, 'status' => 400];
        }

        // Step 3: Type-check required fields
        foreach ($required as $fieldName => $fieldType) {
            if (!TypeChecker::check($fieldType, $target[$fieldName])) {
                $errors[] = "Invalid value for required field {$fieldName}, expected type: {$fieldType}";
            }
        }
        if ($errors !== []) {
            return ['errors' => $errors, 'status' => 400];
        }

        // Step 4: Type-check optional fields when present and non-empty
        foreach ($optional as $fieldName => $fieldType) {
            if (array_key_exists($fieldName, $target) && !self::isOptionalFieldEmpty($target[$fieldName], $fieldType)) {
                if (!TypeChecker::check($fieldType, $target[$fieldName])) {
                    $errors[] = "Invalid value for optional field {$fieldName}, expected type: {$fieldType}";
                }
            }
        }
        if ($errors !== []) {
            return ['errors' => $errors, 'status' => 400];
        }

        return ['errors' => [], 'status' => 200];
    }

    /**
     * Validate POST string lengths against `"min|max"` constraints.
     *
     * @param array<mixed> $post
     * @param array<string, string> $stringPosts
     * @return list<string> Empty list means valid
     */
    public static function validateStringLengths(array $post, array $stringPosts): array
    {
        $errors = [];

        foreach ($stringPosts as $key => $constraint) {
            if (!isset($post[$key])) {
                $errors[] = "Missing POST key '{$key}'";
                continue;
            }

            $min = 0;
            $max = PHP_INT_MAX;

            if ($constraint !== '') {
                [$minConstraint, $maxConstraint] = explode('|', $constraint) + [0, null];
                if (is_numeric($minConstraint)) {
                    $min = (int) $minConstraint;
                }
                if (is_numeric($maxConstraint)) {
                    $max = (int) $maxConstraint;
                }
            }

            if (!is_string($post[$key])) {
                $errors[] = "POST key '{$key}' is not a string";
                continue;
            }

            $stringLength = strlen($post[$key]);
            if ($stringLength < $min || $stringLength > $max) {
                $errors[] = "String length for post '{$key}' is {$stringLength}, which is outside the range ({$min}-{$max})";
            }
        }

        return $errors;
    }

    public static function decimalValueToString(mixed $value): string|false
    {
        if (is_string($value)) {
            return trim($value);
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return false;
    }

    private static function isMissingRequiredValue(mixed $value, string $fieldType): bool
    {
        if ($value === null) {
            return true;
        }

        if (self::allowsZeroAsPresent($fieldType)) {
            return is_string($value) && trim($value) === '';
        }

        return empty($value);
    }

    private static function isOptionalFieldEmpty(mixed $value, string $fieldType): bool
    {
        if ($value === null) {
            return true;
        }

        if (self::allowsZeroAsPresent($fieldType)) {
            return is_string($value) && trim($value) === '';
        }

        return empty($value);
    }

    /** Numeric schema types treat 0 / "0.00" as present (not empty). */
    private static function allowsZeroAsPresent(string $fieldType): bool
    {
        $baseType = strtolower(ltrim($fieldType, '?'));

        if (str_starts_with($baseType, 'decimal')) {
            return true;
        }

        return in_array($baseType, ['int', 'integer', 'float', 'double', 'number', 'positive_int', 'timestamp'], true);
    }
}
