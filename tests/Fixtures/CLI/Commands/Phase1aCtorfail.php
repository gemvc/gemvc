<?php

declare(strict_types=1);

namespace Gemvc\CLI\Commands;

use Gemvc\CLI\Command;
use RuntimeException;

final class Phase1aCtorfail extends Command
{
    /**
     * @param array<int, mixed> $args
     * @param array<string, mixed> $options
     */
    public function __construct(array $args = [], array $options = [])
    {
        throw new RuntimeException('phase1a-ctor-failure');
    }

    public function execute(): bool
    {
        return true;
    }
}
