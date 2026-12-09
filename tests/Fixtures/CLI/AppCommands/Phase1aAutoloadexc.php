<?php

declare(strict_types=1);

namespace App\CLI\Commands;

use Gemvc\CLI\Command;

/**
 * Must not run if framework candidate autoload throws first.
 */
final class Phase1aAutoloadexc extends Command
{
    public function execute(): bool
    {
        echo "PHASE1A_SHOULD_NOT_RUN_APP_AUTOLOAD_EXC\n";
        return true;
    }
}
