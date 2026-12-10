<?php

declare(strict_types=1);

namespace Gemvc\Http;

use Gemvc\Helper\TypeChecker;
use Gemvc\Helper\TypeHelper;
use Gemvc\Http\Components\RequestAuthTrait;
use Gemvc\Http\Components\RequestListFilterTrait;
use Gemvc\Http\Components\RequestObjectMapper;
use Gemvc\Http\Components\RequestSchemaValidator;
use Gemvc\Http\Components\RequestValueAccessorsTrait;
use Gemvc\Http\JWTToken;
use Gemvc\Http\Response;
use Gemvc\Http\JsonResponse;
/**
 * Unified cross-server HTTP request (Apache, Nginx, FrankenPHP, OpenSwoole).
 *
 * Populated and normalized by {@see StandardHttpRequest} or {@see SwooleRequest}.
 * - Schema validation (`gemvc/helper` TypeChecker; `?field` = optional; unlisted fields rejected):
 *   {@see definePostSchema()}, {@see defineGetSchema()}, {@see definePutSchema()}, {@see definePatchSchema()}, {@see validateStringPosts()}.
 * - Auth: {@see auth()} (401 missing token; 403 invalid token or wrong role), {@see userId()}, {@see userRole()}, {@see getJwtToken()}.
 * - List allowlists (for `Controller::createList()`): {@see findable()} (`find_like`), {@see filterable()} (`filter_by`), {@see sortable()} (`sort_by` / `sort_by_asc`).
 * - Mapping: {@see mapPostToObject()}, {@see mapPutToObject()}, {@see mapPatchToObject()} (`'field' => 'setMethod()'` calls setter).
 */
class Request
{
    use RequestAuthTrait;
    use RequestListFilterTrait;
    use RequestValueAccessorsTrait;

    public ?string $jwtTokenStringInHeader;
    public string $requestedUrl;
    public ?string $queryString;
    public ?string $error;

    public bool $isAuthenticated;
    public bool $isAuthorized;
    private ?JWTToken $token;
    /**
     * @var null|string|array<string>
     */
    public null|string|array $authorizationHeader;
    public ?string $remoteAddress;
    /**
     * @var array<mixed>
     */
    public null|array $files;
    /**
     * @var array<mixed>
     */
    public array $post;

    /**
     * @var array<mixed>
     */
    public null|array $put;

    /**
     * @var array<mixed>
     */
    public null|array $patch;

    /**
     * @var string|array<mixed>
     */
    public string|array $get;
    public string $userMachine;
    public ?string $requestMethod;
    /**
     * Raw request body bytes as received (before JSON/form parse).
     * Used by {@see \Gemvc\Core\InternalTrust} body hash. Empty string when no body.
     */
    public string $rawBody = '';
    /**
     * HTTP headers normalized to lowercase keys (PSR-7 compatible)
     * Populated by StandardHttpRequest (or deprecated ApacheRequest) or SwooleRequest adapters
     * 
     * @var array<string, string>|null
     */
    public ?array $headers = null;
    
    /**
     * APM instance (set by ApiService/ApmFactory for sharing with Controller and other layers)
     * 
     * @var \Gemvc\Core\Apm\ApmInterface|null
     */
    public ?\Gemvc\Core\Apm\ApmInterface $apm = null;
    
    /**
     * APM instance (backward compatibility - same as $apm)
     * 
     * @deprecated Use $apm instead. This property is kept for backward compatibility.
     * @var object|null
     */
    public ?object $tracekit = null;
    
    /**
     * HTTP response code (set by OpenSwooleServer for APM tracing)
     * Used to pass response code to APM flush() since http_response_code() doesn't work in Swoole after headers are sent
     * 
     * @var int|null
     */
    public ?int $_http_response_code = null;
    
    private string $id;
    private string $time;
    private float $start_exec;
    
    /**
     * Service name determined by Bootstrap during routing (e.g., 'User', 'Index')
     * 
     * @var string|null
     */
    private ?string $serviceName = null;
    
    /**
     * Method name determined by Bootstrap during routing (e.g., 'create', 'read', 'index')
     * 
     * @var string|null
     */
    private ?string $methodName = null;

    public mixed $cookies;

    /**
     * Summary of _arr_filterBy
     * @var array<mixed> $_arr_filterBy
     */
    private array $_arr_filterBy = [];

    /**
     * Define which fields are allowed for exact matching
     * @var array<string>
     */
    private array $_arr_find_like = [];

    private ?string $_sort_by;
    private ?string $_sort_by_asc;
    private int $_pageNumber;
    private int $_per_page;

    public ?JsonResponse $response;



    public function __construct()
    {
        $this->token = null;
        $this->response = null;
        $this->files = null;
        $this->cookies = null;
        $this->error = null;
        $this->_sort_by = null;
        $this->_sort_by_asc = null;
        $this->authorizationHeader = null;
        $this->jwtTokenStringInHeader = null;
        $this->requestMethod = null;
        $this->start_exec = microtime(true);
        $this->id = TypeHelper::guid();
        $this->time = TypeHelper::timeStamp();
        $this->isAuthenticated = false;
        $this->isAuthorized = false;
        $this->_pageNumber = 1;
        /** @phpstan-ignore cast.int (QUERY_LIMIT arrives as string from Dotenv) */
        $this->_per_page = (int) ($_ENV['QUERY_LIMIT'] ?? 10);
        $this->post = [];
        $this->put = [];
        $this->patch = [];
        $this->files = [];

    }

    
    public function setApm(\Gemvc\Core\Apm\ApmInterface $apm): void
    {
        $this->apm = $apm;
    }

    public function returnResponse(): JsonResponse
    {
        if(!$this->response)
        {
            return Response::unknownError(null, "No response property set in Request Object");
        }
        return $this->response;
    }

    // Auth, JWT, and list filtering/pagination methods live in RequestAuthTrait and RequestListFilterTrait.

    public function __get(string $name): mixed
    {
        return $this->$name;
    }

    public function getError(): string|null
    {
        return $this->error;
    }

    public function getId(): string
    {
        return $this->id;
    }
    public function getTime(): string
    {
        return $this->time;
    }

    public function getStartExecutionTime(): float
    {
        return $this->start_exec;
    }

    /**
     * Get the HTTP request method (PSR-7 compliant)
     * 
     * @return string HTTP method (GET, POST, PUT, DELETE, etc.)
     */
    public function getMethod(): string
    {
        return $this->requestMethod ?? 'GET';
    }

    /**
     * Get the request URI (PSR-7 compliant)
     * 
     * @return string The request URI
     */
    public function getUri(): string
    {
        return $this->requestedUrl ?? '/';
    }

    /**
     * Get a specific HTTP header value (PSR-7 compliant)
     * 
     * @param string $name Header name (case-insensitive)
     * @return string|null Header value or null if not found
     */
    public function getHeader(string $name): ?string
    {
        if ($this->headers === null) {
            return null;
        }
        
        $normalized = strtolower($name);
        return $this->headers[$normalized] ?? null;
    }
    
    /**
     * Set the service name (called by Bootstrap during routing)
     * 
     * @param string $serviceName The service name (e.g., 'User', 'Index')
     * @return void
     */
    public function setServiceName(string $serviceName): void
    {
        $this->serviceName = $serviceName;
    }
    
    /**
     * Get the service name determined during routing
     * 
     * @return string The service name or 'Index' if not set (default service)
     */
    public function getServiceName(): string
    {
        return $this->serviceName ?? 'Index';
    }
    
    /**
     * Set the method name (called by Bootstrap during routing)
     * 
     * @param string $methodName The method name (e.g., 'create', 'read', 'index')
     * @return void
     */
    public function setMethodName(string $methodName): void
    {
        $this->methodName = $methodName;
    }
    
    /**
     * Get the method name determined during routing
     * 
     * @return string The method name or 'index' if not set
     */
    public function getMethodName(): string
    {
        return $this->methodName ?? 'index';
    }

    // Typed GET/POST scalar and decimal accessors live in RequestValueAccessorsTrait.

    /**
     * @param  array<string> $toValidatePost Define Post Schema to validation
     * @return bool
     * definePostSchma(['email'=>'email' , 'id'=>'int' , '?name' => 'string'])
     * @help   : ?name means it is optional
     * @in     case of false $this->error will be set
     */
    public function definePostSchema(array $toValidatePost): bool
    {
        return $this->defineSchema($toValidatePost, 'post');
    }

    /**
     * Summary of defineGetSchma
     * @param array<string> $toValidateGet
     * @return bool
     */
    public function defineGetSchema(array $toValidateGet): bool
    {
        return $this->defineSchema($toValidateGet, 'get');
    }

    /**
     * @param  array<string> $toValidatePut Define PUT Schema to validation
     * @return bool
     * definePutSchma(['email'=>'email' , 'id'=>'int' , '?name' => 'string'])
     * @help   : ?name means it is optional
     * @in     case of false $this->error will be set
     */
    public function definePutSchema(array $toValidatePut): bool
    {
        return $this->defineSchema($toValidatePut, 'put');
    }

    /**
     * @param  array<string> $toValidatePatch Define Patch Schema to validation
     * @return bool
     * definePatchSchma(['email'=>'email' , 'id'=>'int' , '?name' => 'string'])
     * @help   : ?name means it is optional
     * @in     case of false $this->error will be set
     */
    public function definePatchSchema(array $toValidatePatch): bool
    {
        return $this->defineSchema($toValidatePatch, 'patch');
    }

    public function setPostToObject(object $class): bool
    {
        $errors = RequestObjectMapper::setPost($this->post, $class);
        if ($errors !== []) {
            return $this->setErrorResponse($errors, 422);
        }

        return true;
    }

    /**
     * Validates string lengths in a dictionary against min and max constraints.
     * @param array<string, string> $stringPosts A dictionary where keys are strings and values are strings in the format "min|max" (both min and max are optional).
     * @example $stringPosts = [
     *     'username' => '3|15',  // Min length 3, max length 15
     *     'password' => '8|',    // Min length 8, no max limit
     *     'nickname' => '|20',   // No min limit, max length 20
     *     'bio' => '',           // No min or max limit
     * ];
     * @return bool Returns true if all validations pass, false otherwise. Sets $this->error on failure.
     */
    public function validateStringPosts(array $stringPosts): bool
    {
        $errors = RequestSchemaValidator::validateStringLengths($this->post, $stringPosts);
        if ($errors !== []) {
            $this->error = implode(', ', $errors);
            return false;
        }

        return true;
    }

    public function forwardToRemoteApi(string $remoteApiUrl): JsonResponse
    {

        $jsonResponse = new JsonResponse();
        $caller = new ApiCall();
        if ($this->files !== null) {
            $caller->files = $this->files;
        }
        $caller->authorizationHeader = $this->authorizationHeader;

        $response = $caller->post($remoteApiUrl, $this->post);
        if (!$response) {
            $this->response = $jsonResponse->create($caller->http_response_code, null, 0, $caller->error);
            return $this->response;
        }
        $response = json_decode($response);
        $this->response = $jsonResponse->create($caller->http_response_code, $response);
        return  $this->response;
    }

    /**
     * @param string $remoteApiUrl
     * @param string|null $authorizationHeader
     * @return JsonResponse
     * this function forward incomming post request as post to remote API and return remote api response as JsonResponse Object
     */
    public function forwardPost(string $remoteApiUrl, ?string $authorizationHeader = null): JsonResponse
    {

        $jsonResponse = new JsonResponse();
        $caller = new ApiCall();
        if ($this->files !== null) {
            $caller->files = $this->files;
        }
        $caller->authorizationHeader = $authorizationHeader ? $authorizationHeader : $this->authorizationHeader;

        $response = $caller->post($remoteApiUrl, $this->post);
        if (!$response) {
            $this->response = $jsonResponse->create($caller->http_response_code, null, 0, $caller->error);
            return $this->response;
        }
        $response = json_decode($response);
        $this->response =$jsonResponse->create($caller->http_response_code, $response);
        return $this->response;
    }

    /**
     * if $manualMap is null then map all post to object
     * if $manualMap is not null then map only the post that are in the $manualMap
     * if success return object, if failed return null and set $this->error and $this->response
     * @param object $object
     * @param array<string>|null  $manualMap
     * @return object|null
     */
    public function mapPostToObject(object $object, ?array $manualMap = null): null|object
    {
        return $this->mapPayloadToObject($this->post, $object, $manualMap, 'post');
    }

    /**
     * if $manualMap is null then map all put to object
     * if $manualMap is not null then map only the put that are in the $manualMap
     * if success return object, if failed return null and set $this->error and $this->response
     * @param object $object
     * @param array<string>|null  $manualMap
     * @return object|null
     */
    public function mapPutToObject(object $object, ?array $manualMap = null): null|object
    {
        return $this->mapPayloadToObject($this->put, $object, $manualMap, 'put');
    }

    /**
     * if $manualMap is null then map all patch to object
     * if $manualMap is not null then map only the patch keys in $manualMap
     * if success return object, if failed return null and set $this->error and $this->response
     * @param object $object
     * @param array<string>|null  $manualMap
     * @return object|null
     */
    public function mapPatchToObject(object $object, ?array $manualMap = null): null|object
    {
        return $this->mapPayloadToObject($this->patch, $object, $manualMap, 'patch');
    }

    /**
     * Shared mapper for POST/PUT/PATCH payloads onto an object (auto or manual map).
     *
     * @param array<mixed>|null $sourceData
     * @param array<string>|null $manualMap
     */
    private function mapPayloadToObject(?array $sourceData, object $object, ?array $manualMap, string $sourceName): null|object
    {
        $result = RequestObjectMapper::mapPayload($sourceData, $object, $manualMap, $sourceName);
        if ($result['errors'] !== []) {
            $this->setErrorResponse($result['errors'], 422);
            return null;
        }

        return $result['object'];
    }

    public static function mapPost(Request $request, object $object): null|object
    {
        $result = RequestObjectMapper::mapArray($request->post, $object, 'Post');
        if ($result['errors'] !== []) {
            $request->setErrorResponse($result['errors'], 422);
            return null;
        }

        return $result['object'];
    }

    /**
     * Helper method to set error response and return false
     * 
     * @param array<string> $errors List of error messages
     * @param int $responseCode HTTP response code to use
     * @return false Always returns false for convenient method chaining
     */
    private function setErrorResponse(array $errors, int $responseCode = 400): false
    {
        $this->error = implode(', ', $errors);
        
        // Use the response code parameter
        $this->response = match($responseCode) {
            401 => Response::unauthorized($this->error),
            403 => Response::forbidden($this->error),
            422 => Response::unprocessableEntity($this->error),
            default => Response::badRequest($this->error),
        };
        
        return false;
    }

    /**
     * @param  array<string> $schemaDefinition Define data schema for validation
     * @param  string $dataSource Which data source to validate ('post', 'get', 'put', 'patch')
     * @return bool Success or failure of validation
     */
    private function defineSchema(array $schemaDefinition, string $dataSource): bool
    {
        $target = match($dataSource) {
            'get' => $this->get,
            'put' => $this->put,
            'patch' => $this->patch,
            default => $this->post,
        };

        $result = RequestSchemaValidator::validateSchema($target, $schemaDefinition, $dataSource);
        if ($result['errors'] !== []) {
            return $this->setErrorResponse($result['errors'], $result['status']);
        }

        return true;
    }
}
