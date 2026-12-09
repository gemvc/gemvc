<?php

declare(strict_types=1);

namespace App\CLI\Commands;

use Gemvc\CLI\Command;

final class Phase1aApponly extends Command
{
    public function execute(): bool
    {
        echo "PHASE1A_APP_ONLY\n";
        return true;
    }
}
