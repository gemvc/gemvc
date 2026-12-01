<?php

declare(strict_types=1);

namespace Gemvc\Http\Components;

/**
 * Stateless request-to-object mapper backing {@see \Gemvc\Http\Request}.
 *
 * @internal
 */
final class RequestObjectMapper
{
    /**
     * Map POST/PUT/PATCH payload onto an object (auto-mapping or explicit `$manualMap`).
     *
     * @param array<mixed>|null $sourceData
     * @param array<string>|null $manualMap
     * @return array{object: ?object, errors: list<string>}
     */
    public static function mapPayload(?array $sourceData, object $object, ?array $manualMap, string $sourceName): array
    {
        if (!is_array($sourceData) || count($sourceData) === 0) {
            return ['object' => null, 'errors' => ["No {$sourceName} data available"]];
        }

        if ($manualMap === null) {
            return self::mapArray($sourceData, $object, $sourceName);
        }

        $errors = [];
        foreach ($manualMap as $keyName => $value) {
            if (!isset($sourceData[$keyName])) {
                $errors[] = "Manual map {$sourceName} {$keyName} not found in request";
                continue;
            }
            try {
                if (str_ends_with($value, '()')) {
                    $methodName = substr($value, 0, -2);
                    if (method_exists($object, $methodName)) {
                        $object->$methodName($sourceData[$keyName]);
                    } else {
                        $errors[] = "Method {$value} not found in " . get_class($object);
                    }
                } else {
                    if (property_exists($object, (string) $keyName)) {
                        $object->$keyName = $sourceData[$keyName];
                    } else {
                        $errors[] = "Property {$keyName} not found in " . get_class($object);
                    }
                }
            } catch (\Exception $e) {
                $errors[] = "Error mapping {$sourceName} {$keyName}: " . $e->getMessage();
            }
        }

        if ($errors !== []) {
            return ['object' => null, 'errors' => $errors];
        }

        return ['object' => $object, 'errors' => []];
    }

    /**
     * Auto-map associative array keys to matching properties on `$object`.
     *
     * @param array<mixed, mixed> $assocArray
     * @return array{object: ?object, errors: list<string>}
     */
    public static function mapArray(array $assocArray, object $object, string $sourceName): array
    {
        $keyName = '';
        try {
            foreach ($assocArray as $keyName => $value) {
                if (property_exists($object, (string) $keyName)) {
                    $object->$keyName = $value;
                }
            }
            return ['object' => $object, 'errors' => []];
        } catch (\Exception $e) {
            return [
                'object' => null,
                'errors' => ["{$sourceName} {$keyName} cannot be set to " . get_class($object) . ' because: ' . $e->getMessage()],
            ];
        }
    }

    /**
     * Copy matching POST keys onto `$object` properties.
     *
     * @param array<mixed> $post
     * @return list<string> Empty list on success
     */
    public static function setPost(array $post, object $object): array
    {
        try {
            foreach ($post as $key => $value) {
                if (property_exists($object, (string) $key)) {
                    $object->$key = $value;
                }
            }
            return [];
        } catch (\Exception $e) {
            return ['Error mapping post data to object: ' . $e->getMessage()];
        }
    }
}
