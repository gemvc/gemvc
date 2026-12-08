<?php

declare(strict_types=1);

namespace Gemvc\Core\Documentation;

use Gemvc\Helper\ProjectHelper;
use Gemvc\Response\Contracts\ResponseDocSpec;

/**
 * Loads convention-based mock response files from `app/mockResponse/{Service}/{method}.{ext}`.
 *
 * Maps {@see ResponseDocSpec} syntax hints to canonical file extensions (`.json`, `.toon`, `.csv`,
 * `.xml`, `.html`, `.sse`, `.ndjson`, `.proto`, `.graphql`, `.txt`) with strict identifier and
 * `realpath()` containment checks (zero path-traversal or symlink-escape risk).
 */
final class MockResponseFileLoader
{
    private const MAX_FILE_BYTES = 65536;

    /**
     * @var list<string>
     */
    private const ALLOWED_EXTENSIONS = [
        'json',
        'toon',
        'csv',
        'xml',
        'html',
        'sse',
        'ndjson',
        'proto',
        'graphql',
        'txt',
    ];

    /**
     * Default `app/mockResponse` directory when the project has an `app` folder.
     */
    public static function defaultDirectory(): ?string
    {
        try {
            return ProjectHelper::appDir() . DIRECTORY_SEPARATOR . 'mockResponse';
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    public static function extensionsForSyntax(string $syntaxHint): array
    {
        return match ($syntaxHint) {
            ResponseDocSpec::SYNTAX_TOON => ['toon', 'txt'],
            ResponseDocSpec::SYNTAX_CSV => ['csv', 'txt'],
            ResponseDocSpec::SYNTAX_XML => ['xml'],
            ResponseDocSpec::SYNTAX_HTML => ['html'],
            ResponseDocSpec::SYNTAX_SSE => ['sse', 'txt'],
            ResponseDocSpec::SYNTAX_NDJSON => ['ndjson', 'json'],
            ResponseDocSpec::SYNTAX_PROTOBUF => ['proto', 'json', 'txt'],
            ResponseDocSpec::SYNTAX_GRAPHQL => ['graphql', 'json'],
            ResponseDocSpec::SYNTAX_BINARY => ['txt', 'json'],
            ResponseDocSpec::SYNTAX_TEXT => ['txt'],
            default => ['json'],
        };
    }

    /**
     * Load `{mockResponseDir}/{serviceShortName}/{method}.{ext}` if present and safe.
     *
     * @return array{content: string, extension: string}|null
     */
    public static function load(
        string $serviceShortName,
        string $method,
        ?string $mockResponseDir = null,
        ?string $preferredSyntaxHint = null,
    ): ?array {
        if (!self::isSafeIdentifier($serviceShortName) || !self::isSafeIdentifier($method)) {
            return null;
        }

        $dir = $mockResponseDir ?? self::defaultDirectory();
        if ($dir === null || $dir === '' || !is_dir($dir)) {
            return null;
        }

        $rootReal = realpath($dir);
        if ($rootReal === false || !is_dir($rootReal)) {
            return null;
        }

        $serviceDir = $rootReal . DIRECTORY_SEPARATOR . $serviceShortName;
        if (!is_dir($serviceDir)) {
            return null;
        }

        $serviceReal = realpath($serviceDir);
        if ($serviceReal === false || !self::pathIsInside($serviceReal, $rootReal)) {
            return null;
        }

        $candidates = $preferredSyntaxHint !== null
            ? array_values(array_unique(array_merge(
                self::extensionsForSyntax($preferredSyntaxHint),
                self::ALLOWED_EXTENSIONS,
            )))
            : self::ALLOWED_EXTENSIONS;

        foreach ($candidates as $ext) {
            $filePath = $serviceReal . DIRECTORY_SEPARATOR . $method . '.' . $ext;
            if (!is_file($filePath)) {
                continue;
            }

            $realFile = realpath($filePath);
            if ($realFile === false || !self::pathIsInside($realFile, $serviceReal)) {
                return null;
            }

            $size = filesize($realFile);
            if (!is_int($size) || $size > self::MAX_FILE_BYTES) {
                return null;
            }

            $raw = @file_get_contents($realFile);
            if (!is_string($raw) || trim($raw) === '') {
                return null;
            }

            return [
                'content' => $raw,
                'extension' => $ext,
            ];
        }

        return null;
    }

    private static function isSafeIdentifier(string $value): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $value) === 1;
    }

    private static function pathIsInside(string $path, string $root): bool
    {
        $pathN = str_replace('\\', '/', $path);
        $rootN = rtrim(str_replace('\\', '/', $root), '/');

        return $pathN === $rootN || str_starts_with($pathN, $rootN . '/');
    }
}
