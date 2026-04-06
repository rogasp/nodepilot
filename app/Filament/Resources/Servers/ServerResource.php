<?php

namespace App\Filament\Resources\Servers;

use App\Domain\Ssh\SshKeyProvisioner;
use App\Filament\Resources\Servers\Pages\CreateServer;
use App\Filament\Resources\Servers\Pages\EditServer;
use App\Filament\Resources\Servers\Pages\ListServers;
use App\Filament\Resources\Servers\Pages\ViewServer;
use App\Models\Server;
use App\Models\SshKey;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Str;
use Livewire\Component as LivewireComponent;

class ServerResource extends Resource
{
    protected static ?string $model = Server::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedServerStack;

    protected static ?string $navigationLabel = 'Servers';

    protected static ?string $modelLabel = 'Server';

    protected static ?string $pluralModelLabel = 'Servers';

    protected static ?string $recordTitleAttribute = 'name';

    protected static function hasInlineGeneratedKeyReveal(mixed $livewire): bool
    {
        return is_object($livewire) && filled(data_get($livewire, 'inlineGeneratedSshKeyReveal.private_key'));
    }

    protected static function getInlineGeneratedKeyRevealValue(mixed $livewire, string $key): ?string
    {
        if (! is_object($livewire)) {
            return null;
        }

        $value = data_get($livewire, sprintf('inlineGeneratedSshKeyReveal.%s', $key));

        return is_string($value) ? $value : null;
    }

    protected static function getInlineSshKeyAction(): Action
    {
        return Action::make('createSshKey')
            ->label('New SSH key')
            ->icon(Heroicon::OutlinedPlus)
            ->modalWidth('4xl')
            ->stickyModalFooter()
            ->closeModalByClickingAway(false)
            ->closeModalByEscaping(false)
            ->modalHeading(fn (LivewireComponent $livewire): string => static::hasInlineGeneratedKeyReveal($livewire)
                ? 'Store the generated private key'
                : 'Create SSH key')
            ->modalDescription(fn (LivewireComponent $livewire): string => static::hasInlineGeneratedKeyReveal($livewire)
                ? 'Copy the private key now, place only the public key on the target server, and keep the private key in the external location you entered.'
                : 'Create a key without leaving the server form.')
            ->modalSubmitActionLabel(fn (LivewireComponent $livewire): string => static::hasInlineGeneratedKeyReveal($livewire)
                ? 'I stored the private key'
                : 'Create SSH key')
            ->modalCancelAction(fn (Action $action, LivewireComponent $livewire): Action|bool => static::hasInlineGeneratedKeyReveal($livewire) ? false : $action)
            ->schema([
                Section::make('Provisioning')
                    ->schema([
                        Select::make('provisioning_mode')
                            ->label('Provisioning mode')
                            ->options([
                                'generate' => 'Generate a new keypair in Nodepilot',
                                'reference_existing' => 'Register an existing private key reference',
                            ])
                            ->default('generate')
                            ->live()
                            ->disabled(fn (LivewireComponent $livewire): bool => static::hasInlineGeneratedKeyReveal($livewire)),
                        Placeholder::make('inline_provisioning_help')
                            ->label('What happens next')
                            ->content(function (Get $get, LivewireComponent $livewire): string {
                                if (static::hasInlineGeneratedKeyReveal($livewire)) {
                                    return 'The key record already exists and has been selected for this server. Copy the private key now. It will not be shown again after you acknowledge it.';
                                }

                                return match ($get('provisioning_mode')) {
                                    'reference_existing' => 'Register metadata for a private key you already manage outside Nodepilot.',
                                    default => 'Generate a keypair, reveal the private key once, and store it outside Nodepilot using the reference you enter below.',
                                };
                            }),
                    ]),
                Section::make('Key identity')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->disabled(fn (LivewireComponent $livewire): bool => static::hasInlineGeneratedKeyReveal($livewire))
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Get $get, Set $set, ?string $old, ?string $state): void {
                                if (($get('slug') ?? '') !== Str::slug($old ?? '')) {
                                    return;
                                }

                                $set('slug', Str::slug($state ?? ''));
                            }),
                        TextInput::make('slug')
                            ->required()
                            ->disabled(fn (LivewireComponent $livewire): bool => static::hasInlineGeneratedKeyReveal($livewire))
                            ->alphaDash()
                            ->rule('regex:/^[a-z0-9-]+$/')
                            ->maxLength(255)
                            ->unique(SshKey::class, 'slug'),
                        Select::make('algorithm')
                            ->required()
                            ->disabled(fn (LivewireComponent $livewire): bool => static::hasInlineGeneratedKeyReveal($livewire))
                            ->default('ed25519')
                            ->options([
                                'ed25519' => 'Ed25519',
                                'rsa' => 'RSA',
                                'ecdsa' => 'ECDSA',
                            ]),
                    ]),
                Section::make('Storage reference')
                    ->columns(2)
                    ->schema([
                        Select::make('storage_driver')
                            ->required()
                            ->disabled(fn (LivewireComponent $livewire): bool => static::hasInlineGeneratedKeyReveal($livewire))
                            ->default('external_secret')
                            ->options([
                                'system_path' => 'System path',
                                'encrypted_file' => 'Encrypted file',
                                'external_secret' => 'External secret',
                            ]),
                        TextInput::make('private_key_reference')
                            ->required()
                            ->disabled(fn (LivewireComponent $livewire): bool => static::hasInlineGeneratedKeyReveal($livewire))
                            ->maxLength(255)
                            ->helperText('Enter where you will store the private key after it is revealed. Do not paste the private key here.'),
                        Select::make('is_active')
                            ->required()
                            ->disabled(fn (LivewireComponent $livewire): bool => static::hasInlineGeneratedKeyReveal($livewire))
                            ->boolean()
                            ->options([
                                true => 'Active',
                                false => 'Inactive',
                            ])
                            ->default(true),
                    ]),
                Section::make('Authorized key material')
                    ->schema([
                        Textarea::make('public_key')
                            ->required(fn (Get $get): bool => $get('provisioning_mode') === 'reference_existing')
                            ->rows(6)
                            ->hidden(fn (Get $get, LivewireComponent $livewire): bool => $get('provisioning_mode') !== 'reference_existing' || static::hasInlineGeneratedKeyReveal($livewire))
                            ->columnSpanFull(),
                        TextInput::make('fingerprint')
                            ->required(fn (Get $get): bool => $get('provisioning_mode') === 'reference_existing')
                            ->maxLength(255)
                            ->hidden(fn (Get $get, LivewireComponent $livewire): bool => $get('provisioning_mode') !== 'reference_existing' || static::hasInlineGeneratedKeyReveal($livewire))
                            ->unique(SshKey::class, 'fingerprint'),
                        Textarea::make('notes')
                            ->rows(4)
                            ->disabled(fn (LivewireComponent $livewire): bool => static::hasInlineGeneratedKeyReveal($livewire))
                            ->columnSpanFull(),
                    ]),
                Section::make('Generated private key')
                    ->visible(fn (LivewireComponent $livewire): bool => static::hasInlineGeneratedKeyReveal($livewire))
                    ->schema([
                        Placeholder::make('inline_generated_key_warning')
                            ->label('Store this now')
                            ->content('Only the public key belongs on the target server in ~/.ssh/authorized_keys. Store the private key in the external path or secret you entered for Nodepilot to use later.'),
                        TextInput::make('inline_generated_fingerprint')
                            ->label('Generated fingerprint')
                            ->readOnly()
                            ->dehydrated(false)
                            ->default(fn (LivewireComponent $livewire): ?string => static::getInlineGeneratedKeyRevealValue($livewire, 'fingerprint')),
                        Textarea::make('inline_generated_public_key')
                            ->label('Generated public key')
                            ->rows(4)
                            ->readOnly()
                            ->dehydrated(false)
                            ->default(fn (LivewireComponent $livewire): ?string => static::getInlineGeneratedKeyRevealValue($livewire, 'public_key'))
                            ->columnSpanFull(),
                        Textarea::make('inline_generated_private_key')
                            ->label('Generated private key')
                            ->rows(12)
                            ->readOnly()
                            ->dehydrated(false)
                            ->default(fn (LivewireComponent $livewire): ?string => static::getInlineGeneratedKeyRevealValue($livewire, 'private_key'))
                            ->columnSpanFull()
                            ->helperText('Copy this now. The modal will not show it again after you acknowledge it.'),
                    ]),
            ])
            ->action(function (array $data, Action $action, LivewireComponent $livewire): void {
                if (static::hasInlineGeneratedKeyReveal($livewire)) {
                    $livewire->inlineGeneratedSshKeyReveal = null;

                    return;
                }

                $provisioningMode = $data['provisioning_mode'] ?? 'generate';

                unset($data['provisioning_mode']);

                if ($provisioningMode === 'generate') {
                    $generated = app(SshKeyProvisioner::class)->generate(
                        slug: $data['slug'],
                        algorithm: $data['algorithm'],
                    );

                    $sshKey = SshKey::create(array_merge($data, [
                        'fingerprint' => $generated['fingerprint'],
                        'public_key' => $generated['public_key'],
                        'generated_by_system' => true,
                    ]));

                    $livewire->data['ssh_key_id'] = $sshKey->getKey();
                    $livewire->inlineGeneratedSshKeyReveal = [
                        'fingerprint' => $generated['fingerprint'],
                        'public_key' => $generated['public_key'],
                        'private_key' => $generated['private_key'],
                    ];

                    $action->halt();

                    return;
                }

                $sshKey = SshKey::create(array_merge($data, [
                    'generated_by_system' => false,
                ]));

                $livewire->data['ssh_key_id'] = $sshKey->getKey();
            });
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Inventory')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Get $get, Set $set, ?string $old, ?string $state): void {
                                if (($get('slug') ?? '') !== Str::slug($old ?? '')) {
                                    return;
                                }

                                $set('slug', Str::slug($state ?? ''));
                            })
                            ->required()
                            ->maxLength(255),
                        TextInput::make('slug')
                            ->required()
                            ->alphaDash()
                            ->rule('regex:/^[a-z0-9-]+$/')
                            ->maxLength(255)
                            ->unique(ignoreRecord: true)
                            ->helperText('Generated from the name by default, but you can customize it.'),
                        Select::make('environment')
                            ->required()
                            ->options([
                                'home' => 'Home',
                                'lab' => 'Lab',
                                'prod' => 'Prod',
                                'test' => 'Test',
                            ]),
                        TagsInput::make('tags')
                            ->placeholder('Add tags'),
                        Textarea::make('description')
                            ->rows(4)
                            ->columnSpanFull(),
                    ]),
                Section::make('Connectivity')
                    ->columns(2)
                    ->schema([
                        TextInput::make('host')
                            ->required()
                            ->maxLength(255)
                            ->helperText('Accepts a hostname, IPv4 address, or IPv6 address.'),
                        TextInput::make('port')
                            ->required()
                            ->numeric()
                            ->default(22)
                            ->minValue(1)
                            ->maxValue(65535),
                        Select::make('connection_type')
                            ->required()
                            ->default('ssh')
                            ->options([
                                'ssh' => 'SSH',
                            ]),
                        TextInput::make('ssh_user')
                            ->required()
                            ->maxLength(255),
                        Hidden::make('auth_method')
                            ->default('ssh_key'),
                        Select::make('ssh_key_id')
                            ->label('SSH key')
                            ->relationship('sshKey', 'name', fn ($query) => $query->where('is_active', true))
                            ->getOptionLabelFromRecordUsing(fn (SshKey $record): string => "{$record->name} ({$record->fingerprint})")
                            ->searchable()
                            ->preload()
                            ->required()
                            ->suffixAction(static::getInlineSshKeyAction(), true)
                            ->helperText('Select a stored SSH key record or create a new one inline. Password authentication is intentionally unsupported.'),
                    ]),
                Section::make('Management')
                    ->columns(1)
                    ->schema([
                        Select::make('is_active')
                            ->required()
                            ->boolean()
                            ->options([
                                true => 'Active',
                                false => 'Inactive',
                            ])
                            ->default(true),
                    ]),
                Section::make('Runtime metadata')
                    ->columns(2)
                    ->schema([
                        Placeholder::make('has_docker_display')
                            ->label('Docker capability')
                            ->content(fn (?Server $record): string => match (true) {
                                $record === null => 'Not probed yet',
                                $record->has_docker => 'Docker detected',
                                default => 'Docker not detected',
                            }),
                        Placeholder::make('last_status_display')
                            ->label('Last status')
                            ->content(fn (?Server $record): string => $record?->last_status ?? 'Not collected yet'),
                        Placeholder::make('last_seen_at_display')
                            ->label('Last seen at')
                            ->content(fn (?Server $record): string => $record?->last_seen_at?->toDateTimeString() ?? 'Not collected yet'),
                    ]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('host')
                    ->searchable(),
                TextColumn::make('environment')
                    ->badge()
                    ->sortable(),
                TextColumn::make('ssh_user')
                    ->label('SSH user')
                    ->toggleable(),
                TextColumn::make('sshKey.name')
                    ->label('SSH key')
                    ->toggleable(),
                IconColumn::make('has_docker')
                    ->label('Docker')
                    ->boolean(),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
                TextColumn::make('last_status')
                    ->badge()
                    ->placeholder('Unknown'),
                TextColumn::make('last_seen_at')
                    ->label('Last seen')
                    ->dateTime()
                    ->sortable()
                    ->placeholder('Never'),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListServers::route('/'),
            'create' => CreateServer::route('/create'),
            'view' => ViewServer::route('/{record}'),
            'edit' => EditServer::route('/{record}/edit'),
        ];
    }
}
