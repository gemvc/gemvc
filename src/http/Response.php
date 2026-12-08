<?php

declare(strict_types=1);
namespace Gemvc\Http;
use Gemvc\Http\JsonResponse;
/**
 * Static factory for consistent {@see JsonResponse} payloads across all runtimes.
 *
 * Non-standard GEMVC status codes: `209` ({@see updated()}), `210` ({@see deleted()}).
 */
class Response {

    /** HTTP 200 OK */
    public static function success(mixed $data ,?int $count = null , ?string $service_message = null):JsonResponse
    {
        return (new JsonResponse())->success($data ,$count,$service_message);
    }

    /** HTTP 209 Updated (GEMVC convention) */
    public static function updated(mixed $data ,?int $count = null,?string $service_message = null):JsonResponse
    {
        $service_message = $service_message ? 'updated: '.$service_message : 'updated';
        return (new JsonResponse())->updated($data ,$count,$service_message);
    }

    /** HTTP 201 Created */
    public static function created(mixed $data ,?int $count = null,?string $service_message = null):JsonResponse
    {
        $service_message = $service_message ? 'created: '.$service_message : 'created';
        return (new JsonResponse())->created($data ,$count,$service_message);    
    }

    /** HTTP 204 No Content */
    public static function successButNoContentToShow(mixed $data ,?int $count = null,?string $service_message= null):JsonResponse
    {
         $service_message = $service_message ? 'success but no content to show: '.$service_message : 'success no content';
         return (new JsonResponse())->successButNoContentToShow($data ,$count,$service_message);
    }

    /** HTTP 210 Deleted (GEMVC convention) */
    public static function deleted(mixed $data ,?int $count = null,?string $service_message = null):JsonResponse
    {
        $service_message = $service_message ? 'deleted: '.$service_message: 'deleted';
        return (new JsonResponse())->deleted($data ,$count,$service_message);
    }

    /** HTTP 401 Unauthorized (missing/unextractable credentials) */
    public static function unauthorized(?string $service_message = null):JsonResponse
    {
        $service_message = $service_message ? 'unauthorized: '.$service_message : 'unauthorized';
        return (new JsonResponse())->unauthorized($service_message);
    }

    /** HTTP 403 Forbidden (invalid token or insufficient role) */
    public static function forbidden(?string $service_message = null):JsonResponse
    {
        $service_message = $service_message ? 'forbidden: '.$service_message : 'forbidden';
        return (new JsonResponse())->forbidden($service_message);
    }

    /** HTTP 404 Not Found */
    public static function notFound(?string $service_message = null):JsonResponse
    {
        $service_message = $service_message ? 'not found: '.$service_message : 'not found';
        return (new JsonResponse())->notFound($service_message);
    }

    /** HTTP 500 Internal Server Error */
    public static function internalError(?string $service_message = null ):JsonResponse
    {
        $service_message = $service_message ? 'internal error: '.$service_message : 'internal error';
        return (new JsonResponse())->internalError($service_message);
    }

    /** HTTP 500 Unknown Error (with diagnostic payload) */
    public static function unknownError(mixed $data, ?string $service_message = null):JsonResponse
    {
        $service_message = $service_message ? 'unknown error: '.$service_message : 'unknown error';
        return (new JsonResponse())->unknownError($data, $service_message);
    }

    /** HTTP 406 Not Acceptable */
    public static function notAcceptable(?string $service_message = null):JsonResponse
    {
        $service_message = $service_message ? 'not acceptable: '.$service_message : 'not acceptable';
        return (new JsonResponse())->notAcceptable($service_message);
    }

    /** HTTP 409 Conflict */
    public static function conflict(?string $service_message = null):JsonResponse
    {
        $service_message = $service_message ? 'conflict: '.$service_message : 'conflict';
        return (new JsonResponse())->conflict($service_message);
    }

    /** HTTP 415 Unsupported Media Type */
    public static function unsupportedMediaType(?string $service_message = null):JsonResponse
    {
        $service_message = $service_message ? 'unsupported media type: '.$service_message : 'unsupported media type';
        return (new JsonResponse())->unsupportedMediaType($service_message);
    }

    /** HTTP 422 Unprocessable Entity */
    public static function unprocessableEntity(?string $service_message = null):JsonResponse
    {
        $service_message = $service_message ? 'unprocessable entity: '.$service_message : 'unprocessable entity';
        return (new JsonResponse())->unprocessableEntity($service_message);
    }

    /** HTTP 400 Bad Request */
    public static function badRequest(?string $service_message = null):JsonResponse
    {
        $service_message = $service_message ? 'bad request: '.$service_message : 'bad request';
        return (new JsonResponse())->badRequest($service_message);
    }

    /** HTTP 429 Too Many Requests */
    public static function tooManyRequests(?string $service_message = null):JsonResponse
    {
        $service_message = $service_message ? 'too many requests: '.$service_message : 'too many requests';
        return (new JsonResponse())->tooManyRequests($service_message);
    }
}