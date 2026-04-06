<?php

namespace App\Domain\Ssh;

use App\Models\Server;
use RuntimeException;

class HybridSshCommandRunner implements SshCommandRunner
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
        foreach ($this->resolver->preferredTransports($server, $command) as $transportName) {
            $driver = $this->drivers[$transportName] ?? null;

            if ($driver === null || ! $driver->supports($server, $command)) {
                continue;
            }

            return $driver->run($server, $command);
        }

        throw new RuntimeException(sprintf(
            'No command transport is available for capability [%s] on server [%s].',
            $command->transportCapability(),
            $server->slug,
        ));
    }
}