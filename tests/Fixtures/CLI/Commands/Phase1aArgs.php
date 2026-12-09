<?php

declare(strict_types=1);

namespace Gemvc\CLI\Commands;

use Gemvc\CLI\Command;

final class Phase1aArgs extends Command
{
    public function execute(): bool
    {
        echo 'PHASE1A_ARGS:' . json_encode(array_values($this->args), JSON_THROW_ON_ERROR) . "\n";
        return true;
    }
}
