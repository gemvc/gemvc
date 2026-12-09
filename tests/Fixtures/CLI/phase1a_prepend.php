<?php

declare(strict_types=1);

/**
 * Auto-prepend for Phase 1a subprocess tests against bin/gemvc.
 * Registers fixture command classes without changing composer.json / vendor.
 */
spl_autoload_register(static function (string $class): void {
    if ($class === 'Gemvc\\CLI\\Commands\\Phase1aAutoloadexc') {
        throw new \RuntimeException('phase1a-autoload-exception');
    }
    if ($class === 'Gemvc\\CLI\\Commands\\Phase1aAutoloaderr') {
        throw new \Error('phase1a-autoload-error');
    }

    static $map = [
        'Gemvc\\CLI\\Commands\\Phase1aOk' => 'Commands/Phase1aOk.php',
        'Gemvc\\CLI\\Commands\\Phase1aFail' => 'Commands/Phase1aFail.php',
        'Gemvc\\CLI\\Commands\\Phase1aException' => 'Commands/Phase1aException.php',
        'Gemvc\\CLI\\Commands\\Phase1aError' => 'Commands/Phase1aError.php',
        'Gemvc\\CLI\\Commands\\Phase1aCtorfail' => 'Commands/Phase1aCtorfail.php',
        'Gemvc\\CLI\\Commands\\Phase1aLegacyerror' => 'Commands/Phase1aLegacyerror.php',
        'Gemvc\\CLI\\Commands\\Phase1aLegacysuccess' => 'Commands/Phase1aLegacysuccess.php',
        'Gemvc\\CLI\\Commands\\Phase1aSoftsuccess' => 'Commands/Phase1aSoftsuccess.php',
        'Gemvc\\CLI\\Commands\\Phase1aArgs' => 'Commands/Phase1aArgs.php',
        'Gemvc\\CLI\\Commands\\Phase1aPrecedence' => 'Commands/Phase1aPrecedence.php',
        'App\\CLI\\Commands\\Phase1aApponly' => 'AppCommands/Phase1aApponly.php',
        'App\\CLI\\Commands\\Phase1aPrecedence' => 'AppCommands/Phase1aPrecedence.php',
        'App\\CLI\\Commands\\Phase1aAutoloadexc' => 'AppCommands/Phase1aAutoloadexc.php',
        'App\\CLI\\Commands\\Phase1aAutoloaderr' => 'AppCommands/Phase1aAutoloaderr.php',
    ];

    if (!isset($map[$class])) {
        return;
    }

    $path = __DIR__ . '/' . $map[$class];
    if (is_file($path)) {
        require_once $path;
    }
});
