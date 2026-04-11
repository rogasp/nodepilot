<?php

namespace App\Domain\Ssh;

final readonly class SshExecutionResult
{
    public function __construct(
        public int $exitCode,
        public string $output,
        public string $errorOutput,
    ) {}

    public function succeeded(): bool
    {
        return $this->exitCode === 0;
    }
}
