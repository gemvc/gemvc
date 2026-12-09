<?php

declare(strict_types=1);

namespace App\CLI\Commands;

use Gemvc\CLI\Command;

final class Phase1aPrecedence extends Command
{
    public function execute(): bool
    {
        echo "PHASE1A_APP\n";
        return true;
    }
}
