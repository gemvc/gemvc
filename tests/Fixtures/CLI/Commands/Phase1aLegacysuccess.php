<?php

declare(strict_types=1);

namespace Gemvc\CLI\Commands;

use Gemvc\CLI\Command;

final class Phase1aLegacysuccess extends Command
{
    public function execute(): bool
    {
        $this->success('phase1a-legacy-success');
        echo "SHOULD_NOT_PRINT\n";
        return false;
    }
}
