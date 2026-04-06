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

class SshKeyResource extends Resource
{
    protected static ?string $model = SshKey::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static ?string $navigationLabel = 'SSH Keys';

    protected static ?string $modelLabel = 'SSH key';

    protected static ?string $pluralModelLabel = 'SSH keys';

    protected static ?string $recordTitleAttribute = 'name';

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
                            ->hidden(fn (string $operation): bool => $operation !== 'create')
                            ->helperText('Choose generate if you want Nodepilot to create a new SSH keypair for you.'),
                        Placeholder::make('provisioning_guidance')
                            ->label('What you need to provide')
                            ->content(function (Get $get, string $operation): string {
                                if ($operation !== 'create') {
                                    return 'This record already exists. Review the generated public key, fingerprint, and private key reference below.';
                                }

                                return match ($get('provisioning_mode')) {
                                    'reference_existing' => 'Provide the public key, fingerprint, and a secure reference to the private key already stored outside the database.',
                                    default => 'Provide a name and algorithm. Nodepilot will generate the keypair, store the private key on the application host, and show you the public key to install on the target server.',
                                };
                            }),
                    ]),
                Section::make('Key identity')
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
                            ->unique(ignoreRecord: true),
                        Select::make('algorithm')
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
                            ->required(fn (Get $get, string $operation): bool => $operation !== 'create' || $get('provisioning_mode') === 'reference_existing')
                            ->default('system_path')
                            ->options([
                                'system_path' => 'System path',
                                'encrypted_file' => 'Encrypted file',
                                'external_secret' => 'External secret',
                            ])
                            ->hidden(fn (Get $get, string $operation): bool => $operation === 'create' && $get('provisioning_mode') !== 'reference_existing'),
                        TextInput::make('private_key_reference')
                            ->required(fn (Get $get, string $operation): bool => $operation !== 'create' || $get('provisioning_mode') === 'reference_existing')
                            ->maxLength(255)
                            ->hidden(fn (Get $get, string $operation): bool => $operation === 'create' && $get('provisioning_mode') !== 'reference_existing')
                            ->helperText('Point to the private key location or secret reference. Never paste private key material into the database.'),
                        Hidden::make('generated_by_system')
                            ->default(false),
                        Select::make('is_active')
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
                            ->hidden(fn (Get $get, string $operation): bool => $operation === 'create' && $get('provisioning_mode') !== 'reference_existing')
                            ->columnSpanFull()
                            ->helperText('This public key is what must be installed in ~/.ssh/authorized_keys on the target server.'),
                        TextInput::make('fingerprint')
                            ->required(fn (Get $get, string $operation): bool => $operation !== 'create' || $get('provisioning_mode') === 'reference_existing')
                            ->maxLength(255)
                            ->unique(ignoreRecord: true)
                            ->hidden(fn (Get $get, string $operation): bool => $operation === 'create' && $get('provisioning_mode') !== 'reference_existing'),
                        Textarea::make('notes')
                            ->rows(4)
                            ->columnSpanFull(),
                    ]),
                Section::make('Setup guidance')
                    ->schema([
                        Placeholder::make('setup_guidance')
                            ->label('Target server setup')
                            ->content('Install the public key for the selected SSH user in ~/.ssh/authorized_keys with correct ownership and permissions. If Nodepilot generated the key, create the key first, save the record, and then copy the generated public key from the saved record view. Private keys remain outside the database.'),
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
