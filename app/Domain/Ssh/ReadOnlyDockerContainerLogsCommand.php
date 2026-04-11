<?php

namespace App\Domain\Ssh;

use App\Models\ContainerSnapshot;
use App\Models\Server;

final readonly class ReadOnlyDockerContainerLogsCommand implements SshCommand
{
    public const TAIL_LINES = 200;

    public const MAX_OUTPUT_BYTES = 12000;

    public function __construct(
        private Server $server,
        private ContainerSnapshot $containerSnapshot,
    ) {}

    public function transportCapability(): string
    {
        return 'docker_container_logs';
    }

    public function actionType(): string
    {
        return 'docker.container.view_logs';
    }

    public function targetType(): string
    {
        return 'container';
    }

    public function targetName(): string
    {
        return $this->containerSnapshot->container_name;
    }

    public function command(): array
    {
        return [
            'sh',
            '-lc',
            <<<'SCRIPT'
set -eu
output_file="$(mktemp)"

if docker logs --tail "$2" --timestamps "$1" >"$output_file" 2>&1; then
    head -c "$3" "$output_file"
    rm -f "$output_file"
    exit 0
fi

status="$?"
head -c "$3" "$output_file" >&2
rm -f "$output_file"
exit "$status"
SCRIPT,
            'nodepilot-docker-logs',
            $this->containerSnapshot->container_name,
            (string) self::TAIL_LINES,
            (string) self::MAX_OUTPUT_BYTES,
        ];
    }

    public function parameters(): array
    {
        return [
            'profile' => 'docker_container_logs',
            'container_snapshot_id' => $this->containerSnapshot->id,
            'container_name' => $this->containerSnapshot->container_name,
            'image' => $this->containerSnapshot->image,
            'tail_lines' => self::TAIL_LINES,
            'max_output_bytes' => self::MAX_OUTPUT_BYTES,
        ];
    }

    public function timeoutSeconds(): int
    {
        return 20;
    }
}
