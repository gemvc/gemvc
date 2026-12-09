<?php

declare(strict_types=1);

namespace Gemvc\CLI\Commands;

use Gemvc\CLI\Command;
use RuntimeException;

final class Phase1aException extends Command
{
    public function execute(): bool
    {
        throw new RuntimeException('phase1a-exception-message');
    }
}
