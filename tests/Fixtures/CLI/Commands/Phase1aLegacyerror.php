<?php

declare(strict_types=1);

namespace Gemvc\CLI\Commands;

use Gemvc\CLI\Command;

final class Phase1aLegacyerror extends Command
{
    public function execute(): bool
    {
        $this->error('phase1a-legacy-error');
        echo "SHOULD_NOT_PRINT\n";
        return true;
    }
}
