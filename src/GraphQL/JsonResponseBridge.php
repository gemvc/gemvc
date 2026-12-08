<?php

declare(strict_types=1);

namespace Gemvc\GraphQL;

use Gemvc\Http\JsonResponse;

/**
 * Unwrap a Controller/Model {@see JsonResponse} inside a GraphQL resolver.
 *
 * HTTP 4xx/5xx become a client-safe GraphQL error. Do not query Table from resolvers.
 */
final class JsonResponseBridge
{
    /**
     * Return `$response->data` for 2xx/3xx responses, or throw on HTTP >= 400.
     *
     * @throws \GraphQL\Error\UserError When webonyx/graphql-php is installed and status >= 400
     * @throws \RuntimeException When webonyx/graphql-php is not installed and status >= 400
     */
    public static function dataOrThrow(JsonResponse $response): mixed
    {
        if ($response->response_code >= 400) {
            $message = $response->service_message ?? $response->message;
            if ($message === '') {
                $message = 'Request failed';
            }
            if (class_exists(\GraphQL\Error\UserError::class)) {
                throw new \GraphQL\Error\UserError($message);
            }
            throw new \RuntimeException($message);
        }

        return $response->data;
    }
}
