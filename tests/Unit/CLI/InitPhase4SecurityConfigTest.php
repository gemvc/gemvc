<?php

declare(strict_types=1);

namespace Tests\Unit\CLI;

use PHPUnit\Framework\TestCase;

/**
 * Phase 4 static security configuration assertions (templates).
 * Distinct from live HTTP probes.
 */
final class InitPhase4SecurityConfigTest extends TestCase
{
    public function testApacheHtaccessDeniesPrivateDirsEnvVariantsAndPhp(): void
    {
        $ht = (string) file_get_contents(dirname(__DIR__, 3) . '/src/startup/apache/.htaccess');
        $this->assertMatchesRegularExpression('/\(app\|vendor\|bin\|config\|templates\|database\|logs\|storage\)/', $ht);
        $this->assertStringContainsString('\\.env', $ht);
        $this->assertStringContainsString('(php|phtml|phar)', $ht);
        $this->assertStringContainsString('!^/index\\.php(/|$)', $ht);
        $this->assertStringContainsString('[NC]', $ht);
        $this->assertStringContainsString('gemvc', $ht);
        $this->assertStringContainsString('mod_rewrite', $ht);
        $this->assertStringContainsString('AllowOverride', $ht);
    }

    public function testNginxConfFixedIndexPhpScriptContract(): void
    {
        $conf = (string) file_get_contents(dirname(__DIR__, 3) . '/src/startup/nginx/nginx.conf');
        $this->assertStringContainsString('root /var/www/html', $conf);
        // Exact entry only — not a regex that re-derives the executable from the URI
        $this->assertStringContainsString('location = /index.php', $conf);
        $this->assertStringContainsString('fastcgi_param SCRIPT_FILENAME $document_root/index.php;', $conf);
        $this->assertStringContainsString('fastcgi_param SCRIPT_NAME /index.php;', $conf);
        $this->assertStringNotContainsString('fastcgi_split_path_info', $conf);
        $this->assertStringNotContainsString('fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;', $conf);
        $this->assertStringContainsString('location ~* \\.(php|phtml|phar)(/|$)', $conf);
        $this->assertStringContainsString('location ~* /\\.env', $conf);
        $this->assertStringContainsString('database|logs|storage', $conf);
        $this->assertStringContainsString('@gemvc_routing', $conf);
        $this->assertStringContainsString('_gemvc_url_path', $conf);
        // Deny block must appear after the exact entrypoint location
        $entryAt = strpos($conf, 'location = /index.php');
        $denyAt = strpos($conf, 'location ~* \.(php|phtml|phar)(/|$)');
        $this->assertNotFalse($entryAt);
        $this->assertNotFalse($denyAt);
        $this->assertLessThan($denyAt, $entryAt);
    }

    public function testFrankenphpClassicDeniesNonEntrypointPhp(): void
    {
        $cfg = (string) file_get_contents(dirname(__DIR__, 3) . '/src/startup/frankenphp/Caddyfile');
        $this->assertStringContainsString('@denied_php', $cfg);
        $this->assertStringContainsString('path_regexp denied_php (?i)\\.(php|phtml|phar)(/|$)', $cfg);
        $this->assertStringContainsString('not path_regexp allow_index (?i)^/index\\.php(/|$)', $cfg);
        $this->assertStringContainsString('respond @denied_php 404', $cfg);
        $this->assertStringContainsString('/database', $cfg);
        $this->assertStringContainsString('/logs', $cfg);
        $this->assertStringContainsString('/storage', $cfg);
        $this->assertStringContainsString('*.env.*', $cfg);
        $this->assertStringContainsString('try_files {path} /index.php', $cfg);
        $denyAt = strpos($cfg, 'respond @denied_php 404');
        $phpServerAt = strpos($cfg, "\tphp_server {");
        $this->assertNotFalse($denyAt);
        $this->assertNotFalse($phpServerAt);
        $this->assertLessThan($phpServerAt, $denyAt);
    }

    public function testFrankenphpWorkerDeniesNonWorkerPhp(): void
    {
        $cfg = (string) file_get_contents(dirname(__DIR__, 3) . '/src/startup/frankenphp/Caddyfile.worker');
        $this->assertStringContainsString('@denied_php', $cfg);
        $this->assertStringContainsString('path_regexp denied_php (?i)\\.(php|phtml|phar)(/|$)', $cfg);
        $this->assertStringContainsString('not path_regexp allow_worker (?i)^/worker\\.php(/|$)', $cfg);
        $this->assertStringContainsString('worker ./worker.php', $cfg);
        $this->assertStringContainsString('/database', $cfg);
        $this->assertStringContainsString('*.env.*', $cfg);
        $denyAt = strpos($cfg, 'respond @denied_php 404');
        $phpServerAt = strpos($cfg, "\tphp_server {");
        $this->assertNotFalse($denyAt);
        $this->assertNotFalse($phpServerAt);
        $this->assertLessThan($phpServerAt, $denyAt);
    }
}
