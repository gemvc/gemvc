<?php

declare(strict_types=1);

namespace Gemvc\Http;

use Gemvc\Response\Json\JsonResponse as BaseJsonResponse;

/**
 * Default structured JSON HTTP response for GEMVC.
 *
 * Delegates to {@see BaseJsonResponse} (`gemvc/response-json`) while preserving
 * 100% backward compatibility with `Gemvc\Http\JsonResponse` and {@see ResponseInterface}.
 */
class JsonResponse extends BaseJsonResponse implements ResponseInterface
{
}
