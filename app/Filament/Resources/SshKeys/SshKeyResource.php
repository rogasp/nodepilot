<?php

namespace App\Filament\Resources\SshKeys;

use App\Filament\Resources\SshKeys\Pages\CreateSshKey;
use App\Filament\Resources\SshKeys\Pages\EditSshKey;
use App\Filament\Resources\SshKeys\Pages\ListSshKeys;
use App\Filament\Resources\SshKeys\Pages\ViewSshKey;
use App\Models\SshKey;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Str;
use Livewire\Component as LivewireComponent;

class SshKeyResource extends Resource
{
    protected static ?string $model = SshKey::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static ?string $navigationLabel = 'SSH Keys';

    protected static ?string $modelLabel = 'SSH key';

    protected static ?string $pluralModelLabel = 'SSH keys';

    protected static ?string $recordTitleAttribute = 'name';

    protected static function hasGeneratedKeyReveal(mixed $livewire): bool
    {
        return is_object($livewire) && filled(data_get($livewire, 'generatedKeyReveal.private_key'));
    }

    protected static function getGeneratedKeyRevealValue(mixed $livewire, string $key): ?string
    {
        if (! is_object($livewire)) {
            return null;
        }

        $value = data_get($livewire, sprintf('generatedKeyReveal.%s', $key));

        return is_string($value) ? $value : null;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('How this key is provisioned')
                    ->schema([
                        Select::make('provisioning_mode')
                            ->label('Provisioning mode')
                            ->options([
                                'generate' => 'Generate a new keypair in Nodepilot',
                                'reference_existing' => 'Register an existing private key reference',
                            ])
                            ->default('generate')
                            ->live()
                            ->disabled(fn (LivewireComponent $livewire): bool => static::hasGeneratedKeyReveal($livewire))
                            ->hidden(fn (string $operation): bool => $operation !== 'create')
                            ->helperText('Choose generate if you want Nodepilot to create a new SSH keypair, reveal the private key once, and then manage it outside Nodepilot.'),
                        Placeholder::make('provisioning_guidance')
                            ->label('What you need to provide')
                            ->content(function (Get $get, string $operation, LivewireComponent $livewire): string {
                                if ($operation !== 'create') {
                                    return 'This record already exists. Review the generated public key, fingerprint, and private key reference below.';
                                }

                                if (static::hasGeneratedKeyReveal($livewire)) {
                                    return 'The SSH key record is created. Copy the private key now, store it at the external reference you chose, and then acknowledge before leaving this page.';
                                }

                                return match ($get('provisioning_mode')) {
                                    'reference_existing' => 'Provide the public key, fingerprint, and a secure reference to the private key already stored outside the database.',
                                    default => 'Provide a name, algorithm, and the external destination where you will store the private key after Nodepilot reveals it once.',
                                };
                            }),
                    ]),
                Section::make('Key identity')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->disabled(fn (LivewireComponent $livewire): bool => static::hasGeneratedKeyReveal($livewire))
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
                            ->disabled(fn (LivewireComponent $livewire): bool => static::hasGeneratedKeyReveal($livewire))
                            ->required()
                            ->alphaDash()
                            ->rule('regex:/^[a-z0-9-]+$/')
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),
                        Select::make('algorithm')
                            ->disabled(fn (LivewireComponent $livewire): bool => static::hasGeneratedKeyReveal($livewire))
                            ->required()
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
                            ->disabled(fn (LivewireComponent $livewire): bool => static::hasGeneratedKeyReveal($livewire))
                            ->required()
                            ->default('external_secret')
                            ->options([
                                'system_path' => 'System path',
                                'encrypted_file' => 'Encrypted file',
                                'external_secret' => 'External secret',
                            ]),
                        TextInput::make('private_key_reference')
                            ->disabled(fn (LivewireComponent $livewire): bool => static::hasGeneratedKeyReveal($livewire))
                            ->required()
                            ->maxLength(255)
                            ->helperText('Point to the private key location or secret reference that Nodepilot should use later. Never paste private key material into the database.'),
                        Hidden::make('generated_by_system')
                            ->default(false),
                        Select::make('is_active')
                            ->disabled(fn (LivewireComponent $livewire): bool => static::hasGeneratedKeyReveal($livewire))
                            ->required()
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
                            ->required(fn (Get $get, string $operation): bool => $operation !== 'create' || $get('provisioning_mode') === 'reference_existing')
                            ->rows(6)
                            ->hidden(fn (Get $get, string $operation, LivewireComponent $livewire): bool => $operation === 'create' && ($get('provisioning_mode') !== 'reference_existing' || static::hasGeneratedKeyReveal($livewire)))
                            ->columnSpanFull()
                            ->helperText('This public key is what must be installed in ~/.ssh/authorized_keys on the target server.'),
                        TextInput::make('fingerprint')
                            ->required(fn (Get $get, string $operation): bool => $operation !== 'create' || $get('provisioning_mode') === 'reference_existing')
                            ->maxLength(255)
                            ->unique(ignoreRecord: true)
                            ->hidden(fn (Get $get, string $operation, LivewireComponent $livewire): bool => $operation === 'create' && ($get('provisioning_mode') !== 'reference_existing' || static::hasGeneratedKeyReveal($livewire))),
                        Textarea::make('notes')
                            ->disabled(fn (LivewireComponent $livewire): bool => static::hasGeneratedKeyReveal($livewire))
                            ->rows(4)
                            ->columnSpanFull(),
                    ]),
                Section::make('Generated private key')
                    ->visible(fn (string $operation, LivewireComponent $livewire): bool => $operation === 'create' && static::hasGeneratedKeyReveal($livewire))
                    ->schema([
                        Placeholder::make('generated_key_warning')
                            ->label('Store this now')
                            ->content('This private key is shown once. Save it to the external location you entered above, keep it out of the target server, and only place the public key in ~/.ssh/authorized_keys on the target host.'),
                        TextInput::make('generated_fingerprint_display')
                            ->label('Generated fingerprint')
                            ->readOnly()
                            ->dehydrated(false)
                            ->default(fn (LivewireComponent $livewire): ?string => static::getGeneratedKeyRevealValue($livewire, 'fingerprint')),
                        Textarea::make('generated_public_key_display')
                            ->label('Generated public key')
                            ->rows(4)
                            ->readOnly()
                            ->dehydrated(false)
                            ->default(fn (LivewireComponent $livewire): ?string => static::getGeneratedKeyRevealValue($livewire, 'public_key'))
                            ->columnSpanFull(),
                        Textarea::make('generated_private_key_display')
                            ->label('Generated private key')
                            ->rows(12)
                            ->readOnly()
                            ->dehydrated(false)
                            ->default(fn (LivewireComponent $livewire): ?string => static::getGeneratedKeyRevealValue($livewire, 'private_key'))
                            ->columnSpanFull()
                            ->helperText('Copy this private key now. After you acknowledge it, Nodepilot will not show it again.'),
                    ]),
                Section::make('Setup guidance')
                    ->schema([
                        Placeholder::make('setup_guidance')
                            ->label('Target server setup')
                            ->content('Install the public key for the selected SSH user in ~/.ssh/authorized_keys with correct ownership and permissions. Keep the private key in a secure path or secret store that Nodepilot can reference later. Do not place the private key on the target host.'),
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
                TextColumn::make('algorithm')
                    ->badge(),
                TextColumn::make('fingerprint')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('private_key_reference')
                    ->label('Private key reference')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('storage_driver')
                    ->badge(),
                IconColumn::make('generated_by_system')
                    ->label('Generated')
                    ->boolean(),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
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
            'index' => ListSshKeys::route('/'),
            'create' => CreateSshKey::route('/create'),
            'view' => ViewSshKey::route('/{record}'),
            'edit' => EditSshKey::route('/{record}/edit'),
        ];
    }
}
