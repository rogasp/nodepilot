<?php

namespace App\Domain\Ssh;

use App\Models\Server;

class CommandTransportResolver
{
    /**
     * @param  array<string, list<string>>  $transportPreferences
     */
    public function __construct(
        private readonly array $transportPreferences = [],
        private readonly string $fallbackTransport = 'ssh',
    ) {}

    /**
     * @return list<string>
     */
    public function preferredTransports(Server $server, SshCommand $command): array
    {
        $configured = $this->transportPreferences[$command->transportCapability()] ?? [];

        return array_values(array_unique([
            ...$configured,
            $this->baselineTransportFor($server),
            $this->fallbackTransport,
        ]));
    }

    protected function baselineTransportFor(Server $server): string
    {
        return $server->connection_type === 'ssh' ? 'ssh' : $this->fallbackTransport;
    }
}
