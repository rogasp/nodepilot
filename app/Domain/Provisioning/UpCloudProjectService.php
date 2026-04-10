<?php

namespace App\Domain\Provisioning;

use App\Domain\Provisioning\Exceptions\ProvisioningException;
use Illuminate\Support\Arr;
use Throwable;

class UpCloudProjectService implements ProviderProjectService
{
    public function __construct(
        private readonly UpCloudApiClient $client,
        private readonly UpCloudLabelBuilder $labelBuilder,
    ) {}

    public function key(): string
    {
        return 'upcloud';
    }

    public function deleteServer(string $serverId): void
    {
        $server = $this->server($serverId);
        $state = $this->normalizeState($server['state'] ?? '');

        if ($state === 'started') {
            $response = $this->client->post(sprintf('/server/%s/stop', rawurlencode($serverId)), [
                'stop_server' => [
                    'stop_type' => 'soft',
                    'timeout' => '60',
                ],
            ]);

            if ($response->failed()) {
                throw new ProvisioningException($this->failureMessage($response, 'server stop before deletion'));
            }

            $this->waitUntilStopped($serverId);
        } elseif ($state !== 'stopped') {
            $this->waitUntilStopped($serverId);
        }

        $response = $this->client->delete(sprintf('/server/%s?storages=1&backups=delete', rawurlencode($serverId)));

        if ($response->failed()) {
            throw new ProvisioningException($this->failureMessage($response, 'server deletion'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function clearNodepilotLabels(string $serverId): array
    {
        $server = $this->server($serverId);
        $labels = $this->labelsToMap(Arr::get($server, 'labels.label', []));

        return $this->syncServerLabels(
            $serverId,
            $this->labelBuilder->removeNodepilotLabels($labels),
        );
    }

    /**
     * @param  array<string, string>  $labels
     * @return array<string, mixed>
     */
    public function syncServerLabels(string $serverId, array $labels): array
    {
        $response = $this->client->put(sprintf('/server/%s', rawurlencode($serverId)), [
            'server' => [
                'labels' => [
                    'label' => $this->labelBuilder->labelBlocks($labels),
                ],
            ],
        ]);

        if ($response->failed()) {
            throw new ProvisioningException($this->failureMessage($response, 'server label sync'));
        }

        $server = Arr::get($this->payload($response), 'server');

        if (! is_array($server)) {
            return [
                'uuid' => $serverId,
                'labels' => [
                    'label' => $this->labelBuilder->labelBlocks($labels),
                ],
            ];
        }

        return $server;
    }

    /**
     * @return array<string, mixed>
     */
    private function server(string $serverId): array
    {
        $response = $this->client->get(sprintf('/server/%s', rawurlencode($serverId)));

        if ($response->failed()) {
            throw new ProvisioningException($this->failureMessage($response, 'server lookup'));
        }

        $server = Arr::get($this->payload($response), 'server');

        if (! is_array($server)) {
            throw new ProvisioningException('UpCloud server lookup did not return a valid server payload.');
        }

        return $server;
    }

    private function waitUntilStopped(string $serverId): void
    {
        $waitSeconds = max(10, (int) config('services.upcloud.delete_wait_timeout', 120));
        $pollIntervalMicroseconds = 2_000_000;
        $maxAttempts = max(1, (int) ceil($waitSeconds / 2));
        $lastState = 'unknown';

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            $state = $this->normalizeState($this->server($serverId)['state'] ?? '');
            $lastState = $state !== '' ? $state : 'unknown';

            if ($state === 'stopped') {
                return;
            }

            usleep($pollIntervalMicroseconds);
        }

        throw new ProvisioningException(sprintf(
            'UpCloud server deletion requires the server to stop first, but it did not reach stopped state in time. Last known state: %s.',
            $lastState,
        ));
    }

    private function normalizeState(mixed $state): string
    {
        return strtolower(trim((string) $state));
    }

    /**
     * @param  list<array<string, mixed>>|array<string, mixed>  $labels
     * @return array<string, string>
     */
    private function labelsToMap(array $labels): array
    {
        $normalized = [];

        foreach ($this->arrayItems($labels) as $label) {
            $key = trim((string) ($label['key'] ?? ''));

            if ($key === '') {
                continue;
            }

            $normalized[$key] = trim((string) ($label['value'] ?? ''));
        }

        ksort($normalized);

        return $normalized;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function arrayItems(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        if (Arr::isAssoc($value)) {
            return [$value];
        }

        return array_values(array_filter($value, 'is_array'));
    }

    private function failureMessage($response, string $action): string
    {
        $payload = $this->payload($response);
        $message = Arr::get($payload, 'error.error_message')
            ?? Arr::get($payload, 'error.message')
            ?? Arr::get($payload, 'error_message');

        if (is_string($message) && trim($message) !== '') {
            return sprintf('UpCloud %s failed: %s', $action, trim($message));
        }

        $body = trim((string) $response->body());

        if ($body !== '') {
            $body = preg_replace('/\s+/', ' ', $body) ?? $body;
            $body = mb_substr($body, 0, 200);

            return sprintf('UpCloud %s failed with HTTP %d. Response body: %s', $action, $response->status(), $body);
        }

        return sprintf('UpCloud %s failed with HTTP %d.', $action, $response->status());
    }

    /**
     * @return array<string, mixed>
     */
    private function payload($response): array
    {
        try {
            $payload = $response->json();
        } catch (Throwable) {
            return [];
        }

        return is_array($payload) ? $payload : [];
    }
}