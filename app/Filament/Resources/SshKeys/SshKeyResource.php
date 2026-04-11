<?php

namespace App\Filament\Resources\SshKeys;

use App\Filament\Resources\SshKeys\Pages\CreateSshKey;
use App\Filament\Resources\SshKeys\Pages\EditSshKey;
use App\Filament\Resources\SshKeys\Pages\ListSshKeys;
use App\Filament\Resources\SshKeys\Pages\ViewSshKey;
use App\Models\SshKey;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Actions\DeleteAction as TableDeleteAction;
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
                Section::make('Provisioning')
                    ->schema([
                        Placeholder::make('provisioning_guidance')
                            ->label('How this works')
                            ->content(function (string $operation): string {
                                if ($operation !== 'create') {
                                    return 'Nodepilot manages the private key internally. The public key and fingerprint below are what you need when installing access on the target server.';
                                }

                                return 'Nodepilot generates and stores the private key internally. After the key is created you can review and copy the public key from the saved record.';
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
                        TextInput::make('algorithm')
                            ->required()
                            ->default('ed25519')
                            ->datalist(['ed25519', 'rsa', 'ecdsa'])
                            ->disabled(fn (string $operation): bool => $operation !== 'create'),
                    ]),
                Section::make('Public key material')
                    ->schema([
                        TextInput::make('fingerprint')
                            ->label('Fingerprint')
                            ->maxLength(255)
                            ->unique(ignoreRecord: true)
                            ->disabled()
                            ->dehydrated(false)
                            ->hidden(fn (string $operation): bool => $operation === 'create'),
                        Textarea::make('public_key')
                            ->rows(6)
                            ->disabled()
                            ->dehydrated(false)
                            ->hidden(fn (string $operation): bool => $operation === 'create')
                            ->columnSpanFull()
                            ->helperText('Copy this public key to ~/.ssh/authorized_keys on the target server.'),
                        Hidden::make('generated_by_system')
                            ->default(true),
                        Hidden::make('storage_driver')
                            ->default('system_path'),
                        Hidden::make('private_key_reference'),
                        Select::make('is_active')
                            ->required()
                            ->label('Active')
                            ->boolean()
                            ->default(true)
                            ->options([
                                true => 'Active',
                                false => 'Inactive',
                            ]),
                        Textarea::make('notes')
                            ->rows(4)
                            ->columnSpanFull(),
                    ]),
                Section::make('Setup guidance')
                    ->schema([
                        Placeholder::make('setup_guidance')
                            ->label('Target server setup')
                            ->content('Install the public key for the selected SSH user in ~/.ssh/authorized_keys with correct ownership and permissions. Nodepilot keeps the private key internally and uses it for outbound SSH connections.'),
                    ]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Key identity')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('name'),
                        TextEntry::make('slug'),
                        TextEntry::make('algorithm')
                            ->badge(),
                        TextEntry::make('fingerprint')
                            ->copyable(),
                    ]),
                Section::make('Public key material')
                    ->schema([
                        TextEntry::make('public_key')
                            ->copyable()
                            ->columnSpanFull(),
                        TextEntry::make('notes')
                            ->placeholder('No notes recorded.')
                            ->columnSpanFull(),
                    ]),
            ]);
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
                TextColumn::make('servers_count')
                    ->counts('servers')
                    ->label('Servers')
                    ->badge(),
                TextColumn::make('fingerprint')
                    ->searchable()
                    ->toggleable(),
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
                TableDeleteAction::make()
                    ->disabled(fn (SshKey $record): bool => ! static::canDeleteRecord($record))
                    ->tooltip(fn (SshKey $record): ?string => static::deleteBlockedReason($record)),
            ])
            ->toolbarActions([]);
    }

    public static function canDeleteRecord(?SshKey $record): bool
    {
        return $record instanceof SshKey && $record->canBeDeleted();
    }

    public static function deleteBlockedReason(?SshKey $record): ?string
    {
        if (! $record instanceof SshKey || $record->canBeDeleted()) {
            return null;
        }

        return $record->deleteBlockReason();
    }

    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->disabled(fn (?SshKey $record): bool => ! static::canDeleteRecord($record))
            ->tooltip(fn (?SshKey $record): ?string => static::deleteBlockedReason($record));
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
