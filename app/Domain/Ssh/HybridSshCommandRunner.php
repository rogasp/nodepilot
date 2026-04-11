<?php

namespace App\Domain\Ssh;

use App\Models\Server;
use RuntimeException;
use Throwable;

class HybridSshCommandRunner implements ProgressAwareSshCommandRunner, SshCommandRunner
{
    /**
     * @var array<string, CommandTransportDriver>
     */
    private array $drivers;

    /**
     * @param  iterable<CommandTransportDriver>  $drivers
     */
    public function __construct(
        iterable $drivers,
        private readonly CommandTransportResolver $resolver,
    ) {
        $this->drivers = [];

        foreach ($drivers as $driver) {
            $this->drivers[$driver->transportName()] = $driver;
        }
    }

    public function run(Server $server, SshCommand $command): SshExecutionResult
    {
        return $this->runAcrossDrivers($server, $command);
    }

    public function runWithProgress(Server $server, SshCommand $command, callable $onProgress): SshExecutionResult
    {
        return $this->runAcrossDrivers($server, $command, $onProgress);
    }

    /**
     * @param  null|callable(string, string): void  $onProgress
     */
    private function runAcrossDrivers(Server $server, SshCommand $command, ?callable $onProgress = null): SshExecutionResult
    {
        $lastFailureResult = null;
        $lastException = null;

        foreach ($this->resolver->preferredTransports($server, $command) as $transportName) {
            $driver = $this->drivers[$transportName] ?? null;

            if ($driver === null || ! $driver->supports($server, $command)) {
                continue;
            }

            try {
                $result = $onProgress !== null && $driver instanceof ProgressAwareSshCommandRunner
                    ? $driver->runWithProgress($server, $command, $onProgress)
                    : $driver->run($server, $command);
            } catch (Throwable $throwable) {
                $lastException = $throwable;

                continue;
            }

            if ($result->succeeded()) {
                return $result;
            }

            $lastFailureResult = $result;
        }

        if ($lastFailureResult instanceof SshExecutionResult) {
            return $lastFailureResult;
        }

        if ($lastException instanceof Throwable) {
            throw $lastException;
        }

        throw new RuntimeException(sprintf(
            'No command transport is available for capability [%s] on server [%s].',
            $command->transportCapability(),
            $server->slug,
        ));
    }
}
