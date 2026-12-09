<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use PHPUnit\Framework\TestCase;

/**
 * Isolated Apache httpd + generated .htaccess deny checks (loopback only).
 *
 * Optional live-runtime probe: skips when the macOS-style isolated httpd layout
 * is unavailable. Invalid config, startup failure, or HTTP regressions fail.
 *
 * Uses `httpd -k start` with a temporary config + PidFile (no system apachectl,
 * no FOREGROUND attachment to the PHPUnit process group). Shutdown signals only
 * the PidFile PID and its direct children.
 *
 * No PHP module is loaded — proves deny/non-disclosure, not PHP execution.
 * Distinct from SecurityManagerHttpLiveProbeTest (php -S + SecurityManager).
 *
 * macOS layout (documented): /usr/sbin/httpd, /usr/libexec/apache2/*.so,
 * /private/etc/apache2/mime.types. Other layouts are skipped explicitly.
 */
final class ApacheHtaccessLiveProbeTest extends TestCase
{
    private string $root = '';
    private string $secret = '';
    private string $readyMarker = '';
    private string $conf = '';
    private string $pidFile = '';
    private string $errorLog = '';
    private string $accessLog = '';
    private string $httpdBin = '';
    private int $port = 0;
    private int $httpdPid = 0;

    protected function tearDown(): void
    {
        $this->stopOwnedHttpd();
        if ($this->root !== '' && is_dir($this->root)) {
            $this->removeTree($this->root);
        }
        parent::tearDown();
    }

    public function testIsolatedApacheDeniesPrivateFixtures(): void
    {
        $layout = $this->detectMacOsApacheLayout();
        if ($layout === null) {
            $this->markTestSkipped(
                'Isolated Apache live probe requires macOS httpd layout '
                . '(/usr/sbin/httpd, /usr/libexec/apache2/{mod_rewrite,mod_log_config,mod_alias}.so, '
                . '/private/etc/apache2/mime.types). Release-validate on a host with that layout.'
            );
        }

        $this->httpdBin = $layout['httpd'];
        $this->prepareFixtureRoot($layout);
        $this->startOwnedHttpd();
        $this->assertHttpdReadyViaUniqueFixture();

        $base = "http://127.0.0.1:{$this->port}";
        foreach ([
            '/.env',
            '/.env.local',
            '/app/leak.txt',
            '/database/app.sqlite',
            '/logs/app.log',
            '/evil.php',
            '/Evil.PHP',
            '/index.php.gemvc.bak',
            '/composer.json',
        ] as $path) {
            $this->assertFileExists($this->root . $path);
            $res = $this->httpGet($base . $path);
            $this->assertContains(
                $res['code'],
                [403, 404],
                $path . ' => ' . $res['code'] . ' body=' . substr($res['body'], 0, 120)
            );
            $this->assertStringNotContainsString($this->secret, $res['body'], "Leaked for {$path}");
        }
    }

    /**
     * @return array{httpd:string,modDir:string,mime:string}|null
     */
    private function detectMacOsApacheLayout(): ?array
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            return null;
        }
        $httpd = '/usr/sbin/httpd';
        $modDir = '/usr/libexec/apache2';
        $mime = '/private/etc/apache2/mime.types';
        if (!is_executable($httpd)) {
            return null;
        }
        foreach ([
            'mod_rewrite.so',
            'mod_log_config.so',
            'mod_alias.so',
            'mod_mpm_prefork.so',
            'mod_authz_core.so',
            'mod_authz_host.so',
            'mod_mime.so',
            'mod_dir.so',
            'mod_unixd.so',
            'mod_access_compat.so',
        ] as $mod) {
            if (!is_file($modDir . '/' . $mod)) {
                return null;
            }
        }
        if (!is_file($mime)) {
            return null;
        }
        return ['httpd' => $httpd, 'modDir' => $modDir, 'mime' => $mime];
    }

    /**
     * @param array{httpd:string,modDir:string,mime:string} $layout
     */
    private function prepareFixtureRoot(array $layout): void
    {
        $this->root = sys_get_temp_dir() . '/gemvc_apache_live_' . uniqid('', true);
        mkdir($this->root . '/app', 0777, true);
        mkdir($this->root . '/database', 0777, true);
        mkdir($this->root . '/logs', 0777, true);
        $this->secret = 'APACHE_SECRET_' . bin2hex(random_bytes(8));
        $this->readyMarker = 'APACHE_READY_' . bin2hex(random_bytes(8));

        copy(dirname(__DIR__, 3) . '/src/startup/apache/.htaccess', $this->root . '/.htaccess');

        $fixtures = [
            '/.env' => "X={$this->secret}\n",
            '/.env.local' => "Y={$this->secret}\n",
            '/app/leak.txt' => $this->secret,
            '/database/app.sqlite' => $this->secret,
            '/logs/app.log' => $this->secret,
            '/evil.php' => "<?php echo '{$this->secret}';\n",
            '/Evil.PHP' => "<?php echo '{$this->secret}';\n",
            '/index.php.gemvc.bak' => $this->secret,
            '/composer.json' => "{\"s\":\"{$this->secret}\"}\n",
            '/index.php' => "<?php echo 'INDEX_OK';\n",
            '/probe-ready.txt' => $this->readyMarker . "\n",
        ];
        foreach ($fixtures as $rel => $content) {
            file_put_contents($this->root . $rel, $content);
            $this->assertFileExists($this->root . $rel);
        }

        $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($probe, $errstr);
        $name = stream_socket_get_name($probe, false);
        self::assertIsString($name);
        $this->port = (int) explode(':', $name)[1];
        fclose($probe);

        $this->conf = $this->root . '/httpd.conf';
        $this->pidFile = $this->root . '/httpd.pid';
        $this->errorLog = $this->root . '/error_log';
        $this->accessLog = $this->root . '/access_log';
        $doc = $this->root;
        $modDir = $layout['modDir'];
        $mime = $layout['mime'];
        $user = function_exists('posix_getpwuid') && function_exists('posix_geteuid')
            ? (posix_getpwuid(posix_geteuid())['name'] ?? 'nobody')
            : 'nobody';
        $group = function_exists('posix_getgrgid') && function_exists('posix_getegid')
            ? (posix_getgrgid(posix_getegid())['name'] ?? 'nobody')
            : 'nobody';
        file_put_contents($this->conf, <<<CONF
ServerRoot "/usr"
Listen 127.0.0.1:{$this->port}
PidFile "{$this->pidFile}"
ErrorLog "{$this->errorLog}"
CustomLog "{$this->accessLog}" common
LoadModule mpm_prefork_module {$modDir}/mod_mpm_prefork.so
LoadModule authz_core_module {$modDir}/mod_authz_core.so
LoadModule authz_host_module {$modDir}/mod_authz_host.so
LoadModule mime_module {$modDir}/mod_mime.so
LoadModule dir_module {$modDir}/mod_dir.so
LoadModule rewrite_module {$modDir}/mod_rewrite.so
LoadModule unixd_module {$modDir}/mod_unixd.so
LoadModule access_compat_module {$modDir}/mod_access_compat.so
LoadModule log_config_module {$modDir}/mod_log_config.so
LoadModule alias_module {$modDir}/mod_alias.so
TypesConfig {$mime}
User {$user}
Group {$group}
DocumentRoot "{$doc}"
<Directory "{$doc}">
    Options FollowSymLinks
    AllowOverride All
    Require all granted
    DirectoryIndex index.php
</Directory>
CONF);

        $syntax = [];
        $code = 0;
        exec($this->httpdBin . ' -t -f ' . escapeshellarg($this->conf) . ' 2>&1', $syntax, $code);
        $this->assertSame(
            0,
            $code,
            'httpd -t failed for isolated vhost: ' . implode(' | ', $syntax)
        );
    }

    private function startOwnedHttpd(): void
    {
        $out = [];
        $code = 0;
        exec(
            $this->httpdBin . ' -f ' . escapeshellarg($this->conf) . ' -k start 2>&1',
            $out,
            $code
        );
        $err = is_file($this->errorLog) ? (string) file_get_contents($this->errorLog) : '';
        $this->assertSame(
            0,
            $code,
            'httpd -k start failed: ' . implode(' | ', $out) . ' error_log=' . $err
        );

        $deadline = microtime(true) + 3.0;
        while (microtime(true) < $deadline) {
            if (is_file($this->pidFile)) {
                $pid = (int) trim((string) file_get_contents($this->pidFile));
                if ($pid > 1 && function_exists('posix_kill') && @posix_kill($pid, 0)) {
                    $this->httpdPid = $pid;
                    return;
                }
            }
            usleep(50000);
        }
        $this->fail(
            'httpd started but PidFile was not ready; output=' . implode(' | ', $out)
            . ' error_log=' . $err
        );
    }

    private function assertHttpdReadyViaUniqueFixture(): void
    {
        $url = "http://127.0.0.1:{$this->port}/probe-ready.txt";
        $deadline = microtime(true) + 5.0;
        $last = ['code' => 0, 'body' => ''];
        while (microtime(true) < $deadline) {
            if ($this->httpdPid > 1 && function_exists('posix_kill') && !@posix_kill($this->httpdPid, 0)) {
                $err = is_file($this->errorLog) ? (string) file_get_contents($this->errorLog) : '';
                $this->fail('httpd PID exited before readiness: ' . $err);
            }
            $last = $this->httpGet($url);
            if ($last['code'] === 200 && str_contains($last['body'], $this->readyMarker)) {
                return;
            }
            usleep(50000);
        }
        $err = is_file($this->errorLog) ? (string) file_get_contents($this->errorLog) : '';
        $this->fail(
            'httpd not ready with unique fixture within timeout; '
            . 'last=' . $last['code'] . ' body=' . substr($last['body'], 0, 120)
            . ' error_log=' . $err
        );
    }

    private function stopOwnedHttpd(): void
    {
        $pids = $this->ownedPids();
        if ($pids === []) {
            return;
        }
        $this->signalPids($pids, 15);
        if (!$this->waitPidsExit($pids, 2.0)) {
            $this->signalPids($this->ownedPids(), 9);
            $this->waitPidsExit($this->ownedPids(), 1.0);
        }
        $this->httpdPid = 0;
    }

    /** @return list<int> */
    private function ownedPids(): array
    {
        $pids = [];
        if ($this->httpdPid > 1) {
            $pids[] = $this->httpdPid;
        }
        if ($this->pidFile !== '' && is_file($this->pidFile)) {
            $fromFile = (int) trim((string) file_get_contents($this->pidFile));
            if ($fromFile > 1) {
                $pids[] = $fromFile;
            }
        }
        $roots = $pids;
        foreach ($roots as $rootPid) {
            $children = [];
            exec('pgrep -P ' . (int) $rootPid . ' 2>/dev/null', $children);
            foreach ($children as $child) {
                $cid = (int) $child;
                if ($cid > 1) {
                    $pids[] = $cid;
                }
            }
        }
        return array_values(array_unique($pids));
    }

    /** @param list<int> $pids */
    private function signalPids(array $pids, int $signal): void
    {
        if (!function_exists('posix_kill')) {
            return;
        }
        foreach ($pids as $pid) {
            if ($pid > 1) {
                @posix_kill($pid, $signal);
            }
        }
    }

    /** @param list<int> $pids */
    private function waitPidsExit(array $pids, float $seconds): bool
    {
        if ($pids === [] || !function_exists('posix_kill')) {
            return true;
        }
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            $alive = false;
            foreach ($pids as $pid) {
                if ($pid > 1 && @posix_kill($pid, 0)) {
                    $alive = true;
                    break;
                }
            }
            if (!$alive) {
                return true;
            }
            usleep(50000);
        }
        return false;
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
