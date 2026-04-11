<?php

namespace App\Filament\Resources\DockerProjects;

use App\Filament\Resources\DockerProjects\Pages\CreateDockerProject;
use App\Filament\Resources\DockerProjects\Pages\EditDockerProject;
use App\Filament\Resources\DockerProjects\Pages\ListDockerProjects;
use App\Filament\Resources\DockerProjects\Pages\ViewDockerProject;
use App\Models\DockerProject;
use App\Models\Server;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class DockerProjectResource extends Resource
{
    protected static ?string $model = DockerProject::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static ?string $navigationLabel = 'Docker Projects';

    protected static ?string $modelLabel = 'Docker project';

    protected static ?string $pluralModelLabel = 'Docker projects';

    protected static ?string $recordTitleAttribute = 'name';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('server')
            ->withCount('containerSnapshots');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Project identity')
                    ->columns(2)
                    ->schema([
                        Select::make('server_id')
                            ->label('Server')
                            ->options(Server::query()->orderBy('name')->pluck('name', 'id'))
                            ->searchable()
                            ->preload()
                            ->required(),
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('path')
                            ->required()
                            ->maxLength(255)
                            ->columnSpanFull(),
                        TextInput::make('compose_file')
                            ->maxLength(255)
                            ->placeholder('compose.yaml'),
                        Select::make('is_managed')
                            ->label('Managed')
                            ->boolean()
                            ->required()
                            ->default(true)
                            ->options([
                                true => 'Managed',
                                false => 'Inventory only',
                            ]),
                        DateTimePicker::make('last_deployed_at')
                            ->seconds(false),
                    ]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Project identity')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('name'),
                        TextEntry::make('server.name')
                            ->label('Server'),
                        TextEntry::make('path'),
                        TextEntry::make('compose_file')
                            ->placeholder('Not recorded'),
                        TextEntry::make('is_managed')
                            ->label('Managed state')
                            ->state(fn (DockerProject $record): string => $record->is_managed ? 'Managed' : 'Inventory only')
                            ->badge(),
                        TextEntry::make('last_deployed_at')
                            ->label('Last deployed')
                            ->placeholder('Not recorded')
                            ->dateTime(),
                        TextEntry::make('container_snapshots_count')
                            ->label('Linked containers')
                            ->state(fn (DockerProject $record): int => $record->containerSnapshots()->count()),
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
                TextColumn::make('server.name')
                    ->label('Server')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('path')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('compose_file')
                    ->label('Compose file')
                    ->placeholder('Not recorded')
                    ->toggleable(),
                IconColumn::make('is_managed')
                    ->label('Managed')
                    ->boolean(),
                TextColumn::make('container_snapshots_count')
                    ->label('Linked containers')
                    ->counts('containerSnapshots'),
                TextColumn::make('last_deployed_at')
                    ->label('Last deployed')
                    ->placeholder('Not recorded')
                    ->dateTime()
                    ->sortable(),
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
            'index' => ListDockerProjects::route('/'),
            'create' => CreateDockerProject::route('/create'),
            'view' => ViewDockerProject::route('/{record}'),
            'edit' => EditDockerProject::route('/{record}/edit'),
        ];
    }
}
