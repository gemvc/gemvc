<?php

declare(strict_types=1);

namespace Gemvc\CLI\Commands;

use Gemvc\CLI\Command;

final class Phase1aSoftsuccess extends Command
{
    public function execute(): bool
    {
        $this->success('phase1a-soft-success', false);
        echo "PHASE1A_CONTINUED\n";
        return true;
    }
}
