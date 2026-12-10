# F-137 Windows candidate smoke.
# Production contract: GEMVC generates bin/gemvc.bat only (not bin/gemvc.cmd).
$ErrorActionPreference = "Stop"
$LibraryRoot = $env:GEMVC_LIBRARY_ROOT
$CliDevRoot = $env:GEMVC_CLIDEV_ROOT
$InfraRoot = $env:GEMVC_INFRA_ROOT
if (-not $LibraryRoot -or -not $CliDevRoot) {
  throw "GEMVC_LIBRARY_ROOT and GEMVC_CLIDEV_ROOT are required"
}
if (-not $InfraRoot) { $InfraRoot = $LibraryRoot }

$root = Join-Path $env:RUNNER_TEMP "gemvc space project"
New-Item -ItemType Directory -Force -Path $root | Out-Null
$lib = (Resolve-Path $LibraryRoot).Path.Replace('\', '/')
$dev = (Resolve-Path $CliDevRoot).Path.Replace('\', '/')
Set-Location $root

$composerJson = @"
{
  "name": "tmp/win-rq",
  "require": {
    "php": "^8.2",
    "gemvc/library": "5.22.0-dev",
    "gemvc/cli-dev": "2.0.0-dev"
  },
  "minimum-stability": "dev",
  "prefer-stable": true,
  "repositories": [
    {"type":"path","url":"$lib","options":{"symlink":false,"versions":{"gemvc/library":"5.22.0-dev"}}},
    {"type":"path","url":"$dev","options":{"symlink":false,"versions":{"gemvc/cli-dev":"2.0.0-dev"}}}
  ]
}
"@
Set-Content -Path composer.json -Value $composerJson -Encoding utf8

# Composer executable resolution: .bat and .cmd names on PATH
$composerBat = Get-Command composer.bat -ErrorAction SilentlyContinue
$composerCmd = Get-Command composer.cmd -ErrorAction SilentlyContinue
$composer = Get-Command composer -ErrorAction Stop
Write-Host "composer_path=$($composer.Source)"
if ($composerBat) { Write-Host "composer_bat=$($composerBat.Source)" } else { Write-Host "composer_bat=MISSING" }
if ($composerCmd) { Write-Host "composer_cmd=$($composerCmd.Source)" } else { Write-Host "composer_cmd=MISSING" }
if (-not $composerBat -and -not $composerCmd) {
  throw "Neither composer.bat nor composer.cmd resolved on PATH"
}

& composer update --no-interaction --prefer-dist
if ($LASTEXITCODE -ne 0) { throw "composer update failed" }

$verify = Join-Path $InfraRoot "qualification\smoke\verify-clidev-origin.php"
php $verify $root $CliDevRoot
if ($LASTEXITCODE -ne 0) { throw "cli-dev origin verification failed" }

php vendor/bin/gemvc init --frankenphp --sqlite --non-interactive
if ($LASTEXITCODE -ne 0) { throw "init failed" }

# Production-generated wrapper contract: bin/gemvc.bat only
if (-not (Test-Path "bin\gemvc.bat")) { throw "missing production-generated bin\gemvc.bat" }
if (Test-Path "bin\gemvc.cmd") {
  throw "unexpected bin\gemvc.cmd — production contract is gemvc.bat only"
}
Write-Host "generated_wrapper=bin\gemvc.bat"
$bat = Get-Content "bin\gemvc.bat" -Raw
if ($bat -notmatch 'vendor\\bin\\gemvc') { throw "bat content not a GEMVC vendor launcher" }
Write-Host "wrapper_kind=production_generated_bat"

$help = cmd /c "bin\gemvc.bat --help"
if ($LASTEXITCODE -ne 0) { throw "generated bat --help failed" }
Write-Host $help

php vendor/bin/gemvc db:init
if ($LASTEXITCODE -ne 0) { throw "db:init failed" }
php vendor/bin/gemvc db:migrate --all
if ($LASTEXITCODE -ne 0) { throw "db:migrate failed" }

New-Item -ItemType Directory -Force -Path "app\CLI\commands" | Out-Null
$hello = @'
<?php
namespace App\CLI\Commands;
final class Hello {
    /** @param list<string> $args */
    public function __construct(private array $args = []) {}
    public function execute(): bool { echo "WIN_HELLO_OK\n"; return true; }
}
'@
Set-Content -Path "app\CLI\commands\Hello.php" -Value $hello -Encoding utf8
# Ensure PSR-4 mapping exists for Commands
$composerObj = Get-Content composer.json -Raw | ConvertFrom-Json
if (-not $composerObj.autoload) { $composerObj | Add-Member -NotePropertyName autoload -NotePropertyValue (@{}) }
# dump-autoload after file create
composer dump-autoload -q
$out = php vendor/bin/gemvc hello 2>&1 | Out-String
if ($LASTEXITCODE -ne 0) { throw "application hello dispatch failed: $out" }
if ($out -notmatch "WIN_HELLO_OK") { throw "application hello missing WIN_HELLO_OK output: $out" }
Write-Host "application_dispatch_ok=1"

php vendor/bin/gemvc definitely-not-a-command
if ($LASTEXITCODE -eq 0) { throw "unknown command must fail with non-zero exit" }
Write-Host "unknown_command_nonzero_ok=1"
Write-Host "WINDOWS_SMOKE_PASS=1"
Write-Host "NOTE: Hello.php hand-authored for dispatch evidence; not create:* generated."
