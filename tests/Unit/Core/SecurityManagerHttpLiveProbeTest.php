<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;

/**
 * Live loopback probe of SecurityManager over HTTP via an isolated front controller.
 *
 * Explicitly NOT Apache .htaccess / Nginx / Caddy / OpenSwoole validation.
 */
final class SecurityManagerHttpLiveProbeTest extends TestCase
{
    private string $root = '';
    private string $secret = '';
    /** @var resource|null */
    private $proc = null;
    private int $port = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/gemvc_sec_live_' . uniqid('', true);
        foreach (['app', 'database', 'vendor/pkg', 'logs', 'storage', 'config', 'bin', 'templates'] as $dir) {
            mkdir($this->root . '/' . $dir, 0777, true);
        }
        $this->secret = 'SECRET_PAYLOAD_' . bin2hex(random_bytes(8));

        $files = [
            '/.env' => "TOKEN={$this->secret}\n",
            '/.env.local' => "LOCAL={$this->secret}\n",
            '/.env.production' => "PROD={$this->secret}\n",
            '/app/secret.php' => "<?php echo '{$this->secret}';\n",
            '/database/app.sqlite' => $this->secret,
            '/vendor/pkg/x.php' => "<?php echo '{$this->secret}';\n",
            '/logs/app.log' => $this->secret,
            '/storage/cache.txt' => $this->secret,
            '/config/secrets.ini' => $this->secret,
            '/bin/tool.php' => "<?php echo '{$this->secret}';\n",
            '/templates/mail.html' => $this->secret,
            '/index.php.gemvc.bak' => $this->secret,
            '/.env.gemvc.tmpabcd' => $this->secret,
            '/evil.php' => "<?php echo 'EXECUTED_{$this->secret}';\n",
            '/Evil.PHP' => "<?php echo 'EXECUTED_{$this->secret}';\n",
            '/nginx.conf' => "secret {$this->secret}\n",
            '/composer.json' => "{\"secret\":\"{$this->secret}\"}\n",
        ];
        foreach ($files as $rel => $content) {
            file_put_contents($this->root . $rel, $content);
            $this->assertFileExists($this->root . $rel);
        }

        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $router = <<<PHP
<?php
require {$this->export($autoload)};
use Gemvc\\Core\\SecurityManager;
\$uri = \$_SERVER['REQUEST_URI'] ?? '/';
\$sec = new SecurityManager();
if (!\$sec->isRequestAllowed(\$uri)) {
    \$sec->emitForbidden();
    return true;
}
\$path = parse_url(\$uri, PHP_URL_PATH) ?: '/';
if (\$path === '/api/ping') {
    header('Content-Type: application/json');
    echo json_encode(['ok' => true, 'service' => 'gemvc-probe']);
    return true;
}
if (\$path === '/application') {
    echo 'application-ok';
    return true;
}
\$file = {$this->export($this->root)} . \$path;
if (is_file(\$file)) {
    // Would disclose/execute if SecurityManager failed open
    if (str_ends_with(strtolower(\$path), '.php')) {
        include \$file;
        return true;
    }
    echo file_get_contents(\$file);
    return true;
}
http_response_code(404);
echo 'missing';
return true;
PHP;
        file_put_contents($this->root . '/router.php', $router);
        $this->nullDevice = $null;
    }

    private string $nullDevice = '/dev/null';

    protected function tearDown(): void
    {
        if (is_resource($this->proc)) {
            proc_terminate($this->proc, 9);
            $status = proc_get_status($this->proc);
            if (($status['running'] ?? false) === true) {
                usleep(100000);
                proc_terminate($this->proc, 9);
            }
            proc_close($this->proc);
            $this->proc = null;
        }
        $this->removeTree($this->root);
        parent::tearDown();
    }

    public function testSecurityManagerDeniesFixturesWithoutLeakingOrExecuting(): void
    {
        $this->startServer();
        $base = "http://127.0.0.1:{$this->port}";

        $api = $this->httpGet($base . '/api/ping');
        $this->assertSame(200, $api['code']);
        $this->assertStringContainsString('gemvc-probe', $api['body']);
        $this->assertStringNotContainsString($this->secret, $api['body']);

        $lookalike = $this->httpGet($base . '/application');
        $this->assertSame(200, $lookalike['code']);
        $this->assertStringContainsString('application-ok', $lookalike['body']);

        $denied = [
            '/.env',
            '/.env.local',
            '/.env.production',
            '/app/secret.php',
            '/database/app.sqlite',
            '/vendor/pkg/x.php',
            '/logs/app.log',
            '/storage/cache.txt',
            '/config/secrets.ini',
            '/bin/tool.php',
            '/templates/mail.html',
            '/index.php.gemvc.bak',
            '/.env.gemvc.tmpabcd',
            '/evil.php',
            '/Evil.PHP',
            '/nginx.conf',
            '/composer.json',
            '/evil.php/extra',
            '/%2e%2e/app/secret.php',
        ];
        foreach ($denied as $path) {
            $rel = parse_url($path, PHP_URL_PATH) ?: $path;
            // Fixtures for encoded traversal are not literal files; skip exists-check there
            if (!str_contains($path, '%') && !str_contains($path, '/extra')) {
                $this->assertFileExists($this->root . $rel, "missing fixture for {$path}");
            }
            $res = $this->httpGet($base . $path);
            $this->assertContains($res['code'], [403, 404], $path . ' status');
            $this->assertStringNotContainsString($this->secret, $res['body'], "Leaked for {$path}");
            $this->assertStringNotContainsString('EXECUTED_', $res['body'], "Executed for {$path}");
        }
    }

    private function startServer(): void
    {
        // Bind an ephemeral port first so we do not attach to an unrelated listener.
        $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($probe, "Unable to allocate loopback port: {$errstr}");
        $name = stream_socket_get_name($probe, false);
        self::assertIsString($name);
        $parts = explode(':', $name);
        $this->port = (int) end($parts);
        fclose($probe);

        $cmd = [PHP_BINARY, '-S', "127.0.0.1:{$this->port}", $this->root . '/router.php'];
        $this->proc = proc_open(
            $cmd,
            [
                0 => ['pipe', 'r'],
                1 => ['file', $this->nullDevice, 'w'],
                2 => ['file', $this->nullDevice, 'w'],
            ],
            $pipes,
            $this->root,
            null,
            ['bypass_shell' => true]
        );
        self::assertIsResource($this->proc);
        fclose($pipes[0]);

        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($this->proc);
            if (($status['running'] ?? false) !== true) {
                $this->fail('SecurityManager probe process exited before becoming ready');
            }
            $body = $this->httpGet("http://127.0.0.1:{$this->port}/api/ping");
            if ($body['code'] === 200 && str_contains($body['body'], 'gemvc-probe')) {
                return;
            }
            usleep(50000);
        }
        $this->fail('SecurityManager live probe server failed readiness check within timeout');
    }

    /** @return array{code:int,body:string} */
    private function httpGet(string $url): array
    {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 3,
                'ignore_errors' => true,
                'header' => "Connection: close\r\n",
            ],
        ]);
        $body = @file_get_contents($url, false, $ctx);
        $code = 0;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $code = (int) $m[1];
        }
        return ['code' => $code, 'body' => is_string($body) ? $body : ''];
    }

    private function export(mixed $value): string
    {
        return var_export($value, true);
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $path = $file->getPathname();
            if ($file->isDir()) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
