<?php

namespace App\Domain\Ssh;

use App\Domain\Ssh\Exceptions\ServerStatusCollectionException;
use App\Models\Server;
use App\Models\User;

class ReadOnlyRuntimeTelemetryCollector
{
    public function __construct(
        private readonly SshExecutionService $executionService,
        private readonly ReadOnlyRuntimeTelemetryParser $parser,
    ) {}

    public function collect(Server $server, ?User $user = null): RuntimeTelemetryData
    {
        $result = $this->executionService->execute($user, $server, new ReadOnlyRuntimeTelemetryCommand($server));

        if (! $result->succeeded()) {
            $message = trim($result->errorOutput) !== ''
                ? trim($result->errorOutput)
                : sprintf('The runtime telemetry probe failed with exit code %d.', $result->exitCode);

            throw new ServerStatusCollectionException($message);
        }

        return $this->parser->parse($result->output);
    }
}
