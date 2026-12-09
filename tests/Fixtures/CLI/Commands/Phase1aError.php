<?php

declare(strict_types=1);

namespace Gemvc\CLI\Commands;

use Gemvc\CLI\Command;
use Error;

final class Phase1aError extends Command
{
    public function execute(): bool
    {
        throw new Error('phase1a-error-message');
    }
}
