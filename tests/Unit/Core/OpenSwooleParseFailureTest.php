<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use Gemvc\Core\HttpKernel;
use Gemvc\Core\OpenSwooleServer;
use Gemvc\Core\SecurityManager;
use Gemvc\Http\Emitter\SwooleResponseEmitter;
use PHPUnit\Framework\TestCase;

/**
 * @outputBuffering enabled
 */
class OpenSwooleParseFailureTest extends TestCase
{
    private SecurityManager $security;
    private HttpKernel $kernel;
    private SwooleResponseEmitter $emitter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->security = new SecurityManager();
        $this->kernel = new HttpKernel();
        $this->emitter = new SwooleResponseEmitter();
    }

    public function testInvalidRequestEmitsPrepared400OnceAndDoesNotDispatch(): void
    {
        $response = $this->response();
        OpenSwooleServer::processIncomingRequest(
            $this->incoming(null),
            $response,
            $this->security,
            $this->kernel,
            $this->emitter
        );

        $this->assertSame(1, $response->endCount);
        $this->assertSame(400, $response->statusCode);
        $this->assertStringContainsString('request_uri', $response->body);
        $this->assertStringNotContainsString('app directory not found', $response->body);
        $this->assertTrue($response->hasHeader('Content-Type', 'application/json'));
    }

    public function testValidRequestStillReachesDispatcher(): void
    {
        $response = $this->response();
        OpenSwooleServer::processIncomingRequest(
            $this->incoming('/User/read'),
            $response,
            $this->security,
            $this->kernel,
            $this->emitter
        );

        $this->assertSame(1, $response->endCount);
        $this->assertSame(500, $response->statusCode);
        $this->assertStringContainsString('app directory not found', $response->body);
    }

    public function testValidRequestAfterInvalidRequestUsesTheSameWorkerObjects(): void
    {
        $invalid = $this->response();
        OpenSwooleServer::processIncomingRequest(
            $this->incoming(null),
            $invalid,
            $this->security,
            $this->kernel,
            $this->emitter
        );
        $this->assertSame(400, $invalid->statusCode);
        $this->assertSame(1, $invalid->endCount);

        $valid = $this->response();
        OpenSwooleServer::processIncomingRequest(
            $this->incoming('/User/read'),
            $valid,
            $this->security,
            $this->kernel,
            $this->emitter
        );

        $this->assertSame(1, $valid->endCount);
        $this->assertSame(500, $valid->statusCode);
        $this->assertStringContainsString('app directory not found', $valid->body);
    }

    public function testBlockedPathStillReturns403WithoutParsing(): void
    {
        $response = $this->response();
        OpenSwooleServer::processIncomingRequest(
            $this->incoming('/.env'),
            $response,
            $this->security,
            $this->kernel,
            $this->emitter
        );

        $this->assertSame(1, $response->endCount);
        $this->assertSame(403, $response->statusCode);
        $this->assertStringContainsString('Access Denied', $response->body);
    }

    private function incoming(?string $uri): object
    {
        $server = ['request_method' => 'GET'];
        if ($uri !== null) {
            $server['request_uri'] = $uri;
        }

        return (object) [
            'server' => $server,
            'header' => [],
        ];
    }

    private function response(): object
    {
        return new class {
            public int $statusCode = 0;
            public string $body = '';
            public int $endCount = 0;
            /** @var list<array{name: string, value: string}> */
            public array $sentHeaders = [];

            public function header(string $name, string $value): void
            {
                $this->sentHeaders[] = ['name' => $name, 'value' => $value];
            }

            public function status(int $code, ?string $message = null): void
            {
                $this->statusCode = $code;
            }

            public function end(string $data = ''): void
            {
                $this->endCount++;
                $this->body = $data;
            }

            public function hasHeader(string $name, string $value): bool
            {
                foreach ($this->sentHeaders as $sent) {
                    if ($sent['name'] === $name && $sent['value'] === $value) {
                        return true;
                    }
                }

                return false;
            }
        };
    }
}
