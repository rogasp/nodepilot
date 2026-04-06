<?php

namespace App\Filament\Resources\Servers;

use App\Filament\Resources\Servers\Pages\CreateServer;
use App\Filament\Resources\Servers\Pages\EditServer;
use App\Filament\Resources\Servers\Pages\ListServers;
use App\Filament\Resources\Servers\Pages\ViewServer;
use App\Models\Server;
use App\Models\SshKey;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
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

class ServerResource extends Resource
{
    protected static ?string $model = Server::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedServerStack;

    protected static ?string $navigationLabel = 'Servers';

    protected static ?string $modelLabel = 'Server';

    protected static ?string $pluralModelLabel = 'Servers';

    protected static ?string $recordTitleAttribute = 'name';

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
                            ->helperText('Select a stored SSH key record. Create it first in the SSH Keys section if needed. Password authentication is intentionally unsupported.'),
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
