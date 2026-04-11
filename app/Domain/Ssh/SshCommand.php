<?php

namespace App\Domain\Ssh;

interface SshCommand
{
    public function transportCapability(): string;

    public function actionType(): string;

    public function targetType(): string;

    public function targetName(): string;

    /**
     * @return list<string>
     */
    public function command(): array;

    /**
     * @return array<string, mixed>
     */
    public function parameters(): array;

    public function timeoutSeconds(): int;
}
