<?php

declare(strict_types=1);

namespace Gemvc\CLI\Commands;

use Gemvc\CLI\Command;

final class Phase1aPrecedence extends Command
{
    public function execute(): bool
    {
        echo "PHASE1A_FRAMEWORK\n";
        return true;
    }
}
