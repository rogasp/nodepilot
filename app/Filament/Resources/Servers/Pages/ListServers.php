<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Domain\Actions\AuditLogService;
use App\Domain\Provisioning\Exceptions\ProvisioningException;
use App\Domain\Provisioning\ProvisioningManager;
use App\Filament\Resources\Servers\ServerResource;
use App\Models\ProviderCredential;
use App\Models\Server;
use App\Models\SshKey;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ListServers extends ListRecords
{
    protected static string $resource = ServerResource::class;

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $context
     */
    public function mountAction(string $name, array $arguments = [], array $context = []): mixed
    {
        $result = parent::mountAction($name, $arguments, $context);

        $this->forceRender();

        return $result;
    }

    public function unmountAction(bool $canCancelParentActions = true): void
    {
        parent::unmountAction($canCancelParentActions);

        $this->forceRender();
    }

    protected function getTablePollingInterval(): ?string
    {
        if (filled($this->mountedActions)) {
            return null;
        }

        return '2s';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('provisionHetznerServer')
                ->label('Provision Hetzner server')
                ->icon(Heroicon::OutlinedCloud)
                ->color('gray')
                ->visible(fn (): bool => Filament::auth()->user()?->can('create', Server::class) ?? false)
                ->modalWidth('4xl')
                ->modalHeading('Provision Hetzner server')
                ->modalDescription($this->hetznerProvisioningDescription())
                ->schema([
                    TextInput::make('name')
                        ->required()
                        ->live(onBlur: true)
                        ->afterStateUpdated(function (Get $get, Set $set, ?string $old, ?string $state): void {
                            if (($get('inventory_slug') ?? '') !== Str::slug($old ?? '')) {
                                return;
                            }

                            $set('inventory_slug', Str::slug($state ?? ''));
                        })
                        ->maxLength(255),
                    TextInput::make('inventory_slug')
                        ->label('Inventory slug')
                        ->required()
                        ->alphaDash()
                        ->rule('regex:/^[a-z0-9-]+$/')
                        ->maxLength(255)
                        ->unique(Server::class, 'slug')
                        ->helperText('Used for the Nodepilot inventory record and runtime telemetry endpoint path.'),
                    Select::make('environment')
                        ->required()
                        ->options([
                            'home' => 'Home',
                            'lab' => 'Lab',
                            'prod' => 'Prod',
                            'test' => 'Test',
                        ]),
                    Select::make('ssh_key_id')
                        ->label('Nodepilot SSH key')
                        ->required()
                        ->searchable()
                        ->preload()
                        ->options(fn (): array => SshKey::query()
                            ->where('is_active', true)
                            ->orderBy('name')
                            ->get()
                            ->mapWithKeys(fn (SshKey $record): array => [$record->getKey() => "{$record->name} ({$record->fingerprint})"])
                            ->all())
                        ->suffixAction(ServerResource::getInlineSshKeyAction(), true)
                        ->helperText('The selected Nodepilot SSH key fingerprint is sent to Hetzner. The same public key must already exist in the Hetzner account.'),
                    Select::make('server_type')
                        ->label('Server type')
                        ->required()
                        ->searchable()
                        ->preload()
                        ->options([
                            'cx22' => 'CX22',
                            'cx32' => 'CX32',
                            'cx42' => 'CX42',
                            'cpx11' => 'CPX11',
                            'cpx21' => 'CPX21',
                            'cpx31' => 'CPX31',
                        ]),
                    Select::make('image')
                        ->label('Image')
                        ->required()
                        ->searchable()
                        ->preload()
                        ->options([
                            'ubuntu-24.04' => 'Ubuntu 24.04',
                            'ubuntu-22.04' => 'Ubuntu 22.04',
                            'debian-12' => 'Debian 12',
                            'debian-13' => 'Debian 13',
                        ]),
                    Select::make('location')
                        ->label('Hetzner location')
                        ->searchable()
                        ->preload()
                        ->options([
                            'fsn1' => 'FSN1',
                            'nbg1' => 'NBG1',
                            'hel1' => 'HEL1',
                            'ash' => 'ASH',
                            'hil' => 'HIL',
                        ])
                        ->helperText('Provide either a location or a datacenter.'),
                    Select::make('datacenter')
                        ->label('Hetzner datacenter')
                        ->searchable()
                        ->preload()
                        ->options([
                            'fsn1-dc14' => 'FSN1-DC14',
                            'nbg1-dc3' => 'NBG1-DC3',
                            'hel1-dc2' => 'HEL1-DC2',
                            'ash-dc1' => 'ASH-DC1',
                            'hil-dc1' => 'HIL-DC1',
                        ]),
                    TextInput::make('ssh_user')
                        ->required()
                        ->default('root')
                        ->maxLength(255),
                    Select::make('runtime_telemetry_transport')
                        ->label('Telemetry transport')
                        ->required()
                        ->default('ssh')
                        ->live()
                        ->options([
                            'ssh' => 'SSH only',
                            'push' => 'Push agent to Nodepilot',
                        ]),
                    TextInput::make('runtime_telemetry_token')
                        ->label('Ingest token')
                        ->password()
                        ->revealable()
                        ->default(fn (): string => Str::random(64))
                        ->maxLength(2048)
                        ->required(fn (Get $get): bool => $get('runtime_telemetry_transport') === 'push')
                        ->visible(fn (Get $get): bool => $get('runtime_telemetry_transport') === 'push'),
                    TagsInput::make('tags')
                        ->placeholder('Add tags'),
                    Textarea::make('description')
                        ->rows(4)
                        ->columnSpanFull(),
                ])
                ->action(function (array $data): void {
                    $this->provisionHetznerServer($data);
                }),
            CreateAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function provisionHetznerServer(array $data): void
    {
        $sshKey = SshKey::query()->findOrFail($data['ssh_key_id']);

        try {
            $provisionedServer = app(ProvisioningManager::class)->provisionServer('hetzner_cloud', [
                'name' => $data['name'],
                'server_type' => $data['server_type'],
                'image' => $data['image'],
                'location' => $data['location'] ?: null,
                'datacenter' => $data['datacenter'] ?: null,
                'ssh_user' => $data['ssh_user'],
                'ssh_keys' => [$sshKey->fingerprint],
            ]);

            if (! is_string($provisionedServer->preferredHost) || trim($provisionedServer->preferredHost) === '') {
                throw new ProvisioningException('Hetzner did not return a reachable public IP address, so Nodepilot skipped inventory registration.');
            }

            $server = DB::transaction(function () use ($data, $provisionedServer, $sshKey): Server {
                $server = Server::create([
                    'name' => $data['name'],
                    'slug' => $data['inventory_slug'],
                    'description' => $data['description'] ?: null,
                    'provisioning_source' => 'hetzner_cloud',
                    'provider_server_id' => $provisionedServer->providerServerId,
                    'provisioning_state' => 'awaiting_ssh',
                    'provider_metadata_json' => $provisionedServer->providerMetadata,
                    'host' => $provisionedServer->preferredHost,
                    'port' => 22,
                    'connection_type' => 'ssh',
                    'ssh_user' => $data['ssh_user'],
                    'auth_method' => 'ssh_key',
                    'runtime_telemetry_transport' => $data['runtime_telemetry_transport'],
                    'runtime_telemetry_token' => $data['runtime_telemetry_transport'] === 'push' ? $data['runtime_telemetry_token'] : null,
                    'ssh_key_id' => $sshKey->getKey(),
                    'environment' => $data['environment'],
                    'has_docker' => false,
                    'is_active' => true,
                    'provisioned_at' => now(),
                    'tags' => $data['tags'] ?: null,
                ]);

                $auditLog = app(AuditLogService::class)->start(
                    user: Filament::auth()->user(),
                    server: $server,
                    actionType: 'server.provision',
                    targetType: 'server',
                    targetName: $server->name,
                    parameters: [
                        'provider' => 'hetzner_cloud',
                        'provider_server_id' => $provisionedServer->providerServerId,
                        'server_type' => $data['server_type'],
                        'image' => $data['image'],
                        'location' => $data['location'] ?: null,
                        'datacenter' => $data['datacenter'] ?: null,
                        'ssh_key_id' => $sshKey->getKey(),
                    ],
                );

                app(AuditLogService::class)->markSucceeded(
                    $auditLog,
                    sprintf('Provisioned in Hetzner and registered in Nodepilot with host %s.', $server->host),
                );

                return $server;
            });
        } catch (ProvisioningException $exception) {
            Notification::make()
                ->title('Provisioning failed')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        } catch (Throwable $exception) {
            report($exception);

            Notification::make()
                ->title('Provisioning completed but inventory registration failed')
                ->body('Verify the server in Hetzner before retrying. Nodepilot could not finish creating the local inventory record.')
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Hetzner server provisioned')
            ->body('Registered in Nodepilot. Next step: wait for SSH to come up, then open the server and run Test connection.')
            ->success()
            ->send();

        $this->redirect(ServerResource::getUrl('view', ['record' => $server]));
    }

    protected function hetznerProvisioningDescription(): string
    {
        $credential = ProviderCredential::query()
            ->where('provider_key', 'hetzner_cloud')
            ->where('is_active', true)
            ->orderByDesc('id')
            ->first();

        if ($credential instanceof ProviderCredential) {
            return sprintf('Uses the active Hetzner credential "%s". The resulting machine is registered directly in Nodepilot inventory.', $credential->account_label);
        }

        return 'No active Hetzner credential is configured yet. Provisioning will fail until one is created under Provider Credentials.';
    }
}
