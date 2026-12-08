<?php

declare(strict_types=1);

namespace Gemvc\Http;

use Gemvc\Helper\ProjectHelper;
use Gemvc\Response\Contracts\DocumentableResponseInterface;
use Gemvc\Response\Contracts\ResponseDocSpec;

/**
 * this class is responsible for creating consistently formatted structured JSON responses to use in API
 */
class JsonResponse implements ResponseInterface, DocumentableResponseInterface, \JsonSerializable
{
    public string|false $json_response;
    public int $response_code;
    public string $message;
    public ?int $count;
    public ?string $service_message;
    public mixed $data;
    
    /**
     * APM span reference (set automatically by Response static methods when called from Model)
     * Properties starting with _ are ignored in CRUD operations, so this won't affect database operations
     * 
     * @var array<string, mixed>
     */
    public array $_apm_span = [];
    
    /**
     * Model name for APM (set automatically)
     * 
     * @var string|null
     */
    public ?string $_apm_model_name = null;
    
    /**
     * Method name for APM (set automatically)
     * 
     * @var string|null
     */
    public ?string $_apm_method_name = null;

    public function __construct()
    {
        $this->data = null;
    }

    public function create(int $responseCode,mixed $data ,?	int $count = null ,?string $service_message = null):JsonResponse
    {
        $this->response_code = $responseCode;
        
        $this->message = $this->setHttpMessage($responseCode);

        $this->count = $count;
        $this->service_message = $service_message;
        $this->data = $data;
        $jsonFlags = ProjectHelper::isDevEnvironment() ? JSON_PRETTY_PRINT : 0;
        $this->json_response = json_encode($this->jsonSerialize(), $jsonFlags);
        if(!$this->json_response) {
            $this->response_code = 500;
            $this->message = 'internal error';
            $this->count = 0;
            $this->service_message = 'failure in creating json response in Gemvc/JsonResponse .please check data payload';
            $this->json_response = json_encode($this);
        }
        return $this;
    }

    public function success(mixed $data ,?int $count = null ,?string $service_message = null):JsonResponse
    {
        return $this->create(200, $data, $count, $service_message);
    }

    public function updated(mixed $data ,?int $count = null,?string $service_message = null):JsonResponse
    {
        return $this->create(209, $data, $count, $service_message);
    }

    public function created(mixed $data ,?int $count = null,?string $service_message = null):JsonResponse
    {
        return $this->create(201, $data, $count, $service_message);
    }

    public function successButNoContentToShow(mixed $data ,?int $count = null,?string $service_message= null):JsonResponse
    {
        return $this->create(204, $data, $count, $service_message);
    }
    
    public function deleted(mixed $data ,?int $count = null,?string $service_message = null):JsonResponse
    {
        return $this->create(210, $data, $count, $service_message);
    }
    public function unauthorized(?string $service_message = null):JsonResponse
    {
        return $this->create(401, null, null, $service_message);
    }
    public function forbidden(?string $service_message = null):JsonResponse
    {
        return $this->create(403, null, null, $service_message);
    }
    public function notFound(?string $service_message = null):JsonResponse
    {
        return $this->create(404, null, null, $service_message);
    }

    public function internalError(?string $service_message = null ):JsonResponse
    {
        return $this->create(500, null, null, $service_message);
    }

    public function unknownError(mixed $data, ?string $service_message = null):JsonResponse
    {
        return $this->create(0, $data, null, $service_message);
    }

    public function notAcceptable(?string $service_message = null):JsonResponse
    {
        return $this->create(406, null, null, $service_message);
    }

    public function conflict(?string $service_message = null):JsonResponse
    {
        return $this->create(409, null, null, $service_message);
    }

    public function unsupportedMediaType(?string $service_message = null):JsonResponse
    {
        return $this->create(415, null, null, $service_message);
    }

    public function unprocessableEntity(?string $service_message = null):JsonResponse
    {
        return $this->create(422, null, null, $service_message);
    }
    
    public function badRequest(?string $service_message = null):JsonResponse
    {
        return $this->create(400, null, null, $service_message);
    }

    public function tooManyRequests(?string $service_message = null):JsonResponse
    {
        return $this->create(429, null, null, $service_message);
    }
    public function show():void
    {
        if (!isset($this->json_response) || $this->json_response === false) {
            $this->message = "error in creating json response in Gemvc/JsonResponse .please check data payload because it is false or not set";
            $this->response_code = 500;
            $this->json_response = json_encode("error in creating json response in Gemvc/JsonResponse .please check data payload because it is false or not set");
        }

        // Never die()/exit() — Apache/Nginx Bootstrap may terminate after show(); FrankenPHP worker must stay alive
        header('Content-Type: application/json', true, $this->response_code);
        $payload = is_string($this->json_response) ? $this->json_response : '';
        if ($payload === '') {
            echo json_encode("error in creating json response in Gemvc/JsonResponse .please check data payload");
            return;
        }
        echo $payload;
    }

    /**
     * @param array<string> $items
     */
    public function payloadNeedItems(array $items):void
    {
        $string ="";
        foreach ($items as $item)
        {
            $string .= $item.',';
        }
        $this->badRequest('payload need items:'.$string);
    }

    private function setHttpMessage(int $httpCode):string
    {
        switch($httpCode)
        {
        case 200: 
            return 'OK';
        case 201: 
            return 'created';
        case 204: 
            return 'no-content';
        case 209: 
            return 'updated';
        case 210: 
            return 'deleted';
        case 400: 
            return 'bad request';
        case 401: 
            return 'unauthorized';
        case 403: 
            return 'forbidden';
        case 404: 
            return 'not found';
        case 406: 
            return 'not acceptable';
        case 409: 
            return 'conflict';
        case 415: 
            return 'unsupported media type';
        case 422: 
            return 'unprocessable entity';
        case 429:
            return 'too many requests';
        case 500: 
            return 'internal error';
        default:  
            return 'unknown error';
        }
    }

    public function showSwoole(object $swooleResponse): void
    {
        // @phpstan-ignore-next-line
        $swooleResponse->header('Content-Type', 'application/json');
        
        // Force custom status codes to work with OpenSwoole by providing reason message
        if (in_array($this->response_code, [209, 210])) {
            $statusMessage = $this->response_code === 209 ? 'Updated' : 'Deleted';
            // @phpstan-ignore-next-line
            $swooleResponse->status($this->response_code, $statusMessage);
        } else {
            // @phpstan-ignore-next-line
            $swooleResponse->status($this->response_code);
        }
        
        // @phpstan-ignore-next-line
        $swooleResponse->end($this->json_response);
    }

    /**
 * Custom JSON serialization - excludes internal APM properties
 * 
 * @return array<string, mixed>
 */
public function jsonSerialize(): array
{
    return [
        'response_code' => $this->response_code,
        'message' => $this->message,
        'count' => $this->count,
        'service_message' => $this->service_message,
        'data' => $this->data,
    ];
}

    public function getStatusCode(): int
    {
        return $this->response_code ?? 200;
    }

    public function getContentType(): string
    {
        return self::mediaType();
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return ['Content-Type' => self::mediaType()];
    }

    public static function mediaType(): string
    {
        return 'application/json';
    }

    public static function documentExample(mixed $example, int $statusCode = 200): ResponseDocSpec
    {
        $resolvedStatus = $statusCode;
        if (is_array($example) && isset($example['response_code']) && is_int($example['response_code'])) {
            $resolvedStatus = $example['response_code'];
        }

        if (is_string($example)) {
            $body = $example;
        } else {
            $encoded = json_encode($example, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            $body = is_string($encoded) ? $encoded : '{}';
        }

        return new ResponseDocSpec(
            mediaType: self::mediaType(),
            syntaxHint: ResponseDocSpec::SYNTAX_JSON,
            exampleBody: $body,
            statusCode: $resolvedStatus,
        );
    }

}
