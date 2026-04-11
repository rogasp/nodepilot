<?php

namespace App\Domain\Provisioning;

use App\Domain\Actions\AuditLogService;
use App\Domain\Provisioning\Exceptions\ProvisioningException;
use App\Models\Server;
use App\Models\User;
use Throwable;

class ProviderServerPowerActionService
{
    public function __construct(
        private readonly AuditLogService $auditLog,
        private readonly ProviderCatalog $providerCatalog,
        private readonly ProviderProjectManager $projectManager,
    ) {}

    public function start(Server $server, ?User $user = null): string
    {
        return $this->execute($server, 'start', $user);
    }

    public function stop(Server $server, ?User $user = null): string
    {
        return $this->execute($server, 'stop', $user);
    }

    public function restart(Server $server, ?User $user = null): string
    {
        return $this->execute($server, 'restart', $user);
    }

    public function execute(Server $server, string $action, ?User $user = null): string
    {
        $providerKey = trim((string) $server->provisioning_source);
        $providerServerId = trim((string) $server->provider_server_id);
        $providerName = $this->providerCatalog->providerLabel($providerKey);
        $actionLabel = $this->actionLabel($action);

        $this->assertCanExecute($server, $action, $providerKey, $providerServerId);

        $auditEntry = $this->auditLog->start(
            $user,
            $server,
            sprintf('server.power.%s', $action),
            'server',
            $server->name,
            [
                'provider_key' => $providerKey,
                'provider_server_id' => $providerServerId,
                'requested_action' => $action,
            ],
        );

        try {
            match ($action) {
                'start' => $this->projectManager->startServer($providerKey, $providerServerId),
                'stop' => $this->projectManager->stopServer($providerKey, $providerServerId),
                'restart' => $this->projectManager->restartServer($providerKey, $providerServerId),
                default => throw new ProvisioningException(sprintf('Unsupported provider power action [%s].', $action)),
            };
        } catch (ProvisioningException $exception) {
            $this->auditLog->markFailed($auditEntry, $exception->getMessage());

            throw $exception;
        } catch (Throwable $exception) {
            $message = sprintf('%s request failed: %s', $actionLabel, $exception->getMessage());

            $this->auditLog->markFailed($auditEntry, $message);

            throw new ProvisioningException($message, previous: $exception);
        }

        $message = sprintf(
            'Requested %s for %s in %s. Refresh provider metadata in a moment to confirm the new provider state.',
            strtolower($actionLabel),
            $server->name,
            $providerName,
        );

        $this->auditLog->markSucceeded($auditEntry, $message);

        return $message;
    }

    private function assertCanExecute(Server $server, string $action, string $providerKey, string $providerServerId): void
    {
        if ($providerKey === '' || $providerKey === 'manual') {
            throw new ProvisioningException('Only provider-backed servers can use provider power actions.');
        }

        if ($providerServerId === '') {
            throw new ProvisioningException('This server is not linked to a provider server yet.');
        }

        if ($server->provisioning_state === 'deleted') {
            throw new ProvisioningException('Provider power actions are disabled for servers marked as deleted at the provider.');
        }

        if (! $this->projectManager->supports($providerKey)) {
            throw new ProvisioningException(sprintf('No provider project service is registered for [%s].', $providerKey));
        }

        $requiredCapability = match ($action) {
            'start' => ProviderCapability::CAN_START,
            'stop' => ProviderCapability::CAN_STOP,
            'restart' => ProviderCapability::CAN_RESTART,
            default => null,
        };

        if (! is_string($requiredCapability) || ! $this->providerCatalog->supports($providerKey, $requiredCapability)) {
            throw new ProvisioningException(sprintf('%s is not supported for %s.', $this->actionLabel($action), $this->providerCatalog->providerLabel($providerKey)));
        }

        $currentState = $this->currentState($server);
        $allowedStates = $this->allowedStates($providerKey, $action);

        if ($currentState === null || ! in_array($currentState, $allowedStates, true)) {
            throw new ProvisioningException(sprintf(
                '%s is only available when the saved provider status is %s.',
                $this->actionLabel($action),
                $this->expectedStatesLabel($providerKey, $action),
            ));
        }
    }

    private function currentState(Server $server): ?string
    {
        $status = $this->providerCatalog->metadataValue($server->provisioning_source, $server->provider_metadata_json, 'status');

        if (! is_string($status) || trim($status) === '') {
            return null;
        }

        return strtolower(trim($status));
    }

    /**
     * @return list<string>
     */
    private function allowedStates(string $providerKey, string $action): array
    {
        return match ($providerKey) {
            'hetzner_cloud' => match ($action) {
                'start' => ['off'],
                'stop', 'restart' => ['running'],
                default => [],
            },
            'upcloud' => match ($action) {
                'start' => ['stopped'],
                'stop', 'restart' => ['started'],
                default => [],
            },
            default => [],
        };
    }

    private function expectedStatesLabel(string $providerKey, string $action): string
    {
        $labels = array_map(
            fn (string $state): string => str($state)->replace('_', ' ')->title()->value(),
            $this->allowedStates($providerKey, $action),
        );

        return match (count($labels)) {
            0 => 'a supported state',
            1 => $labels[0],
            default => implode(' or ', $labels),
        };
    }

    private function actionLabel(string $action): string
    {
        return match ($action) {
            'start' => 'Start',
            'stop' => 'Stop',
            'restart' => 'Restart',
            default => str($action)->replace('_', ' ')->title()->value(),
        };
    }
}
