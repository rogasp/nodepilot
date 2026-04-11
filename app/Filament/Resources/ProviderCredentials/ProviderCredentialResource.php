<?php

namespace App\Filament\Resources\ProviderCredentials;

use App\Domain\Provisioning\ProviderCredentialCatalog;
use App\Filament\Resources\ProviderCredentials\Pages\CreateProviderCredential;
use App\Filament\Resources\ProviderCredentials\Pages\EditProviderCredential;
use App\Filament\Resources\ProviderCredentials\Pages\ListProviderCredentials;
use App\Filament\Resources\ProviderCredentials\Pages\ViewProviderCredential;
use App\Models\ProviderCredential;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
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
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class ProviderCredentialResource extends Resource
{
    protected static ?string $model = ProviderCredential::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCloud;

    protected static ?string $navigationLabel = 'Provider Credentials';

    protected static ?string $modelLabel = 'Provider credential';

    protected static ?string $pluralModelLabel = 'Provider credentials';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Provider')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Get $get, Set $set, ?string $old, ?string $state): void {
                                if (($get('slug') ?? '') !== Str::slug($old ?? '')) {
                                    return;
                                }

                                $set('slug', Str::slug($state ?? ''));
                            })
                            ->maxLength(255),
                        TextInput::make('slug')
                            ->required()
                            ->alphaDash()
                            ->rule('regex:/^[a-z0-9-]+$/')
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),
                        Select::make('provider_key')
                            ->label('Provider')
                            ->required()
                            ->live()
                            ->options(fn (ProviderCredentialCatalog $catalog): array => $catalog->providerOptions())
                            ->afterStateUpdated(function (Set $set, ProviderCredentialCatalog $catalog, ?string $state): void {
                                $set('credential_type', $catalog->defaultCredentialType($state));
                            })
                            ->disabled(fn (string $operation): bool => $operation !== 'create'),
                        Select::make('credential_type')
                            ->label('Credential type')
                            ->required()
                            ->options(fn (Get $get, ProviderCredentialCatalog $catalog): array => $catalog->credentialTypeOptions($get('provider_key')))
                            ->disabled(fn (string $operation): bool => $operation !== 'create'),
                        TextInput::make('account_label')
                            ->label('Account label')
                            ->required()
                            ->maxLength(255)
                            ->helperText('Operator-facing label for the provider account or token owner.'),
                        Select::make('is_active')
                            ->required()
                            ->label('Active')
                            ->boolean()
                            ->options([
                                true => 'Active',
                                false => 'Inactive',
                            ])
                            ->default(true),
                    ]),
                Section::make('Secret')
                    ->schema([
                        Placeholder::make('secret_guidance')
                            ->label('How this works')
                            ->content('Provider secrets are stored encrypted and resolved through a dedicated application service. The UI never needs to display the saved secret after creation.'),
                        TextInput::make('provider_secret')
                            ->label(fn (Get $get, ProviderCredentialCatalog $catalog): string => $catalog->secretFieldLabel($get('provider_key'), $get('credential_type')))
                            ->password()
                            ->revealable()
                            ->required(fn (string $operation): bool => $operation === 'create')
                            ->dehydrated(true)
                            ->helperText(fn (Get $get, ProviderCredentialCatalog $catalog): string => $catalog->secretHelperText($get('provider_key'), $get('credential_type'))),
                        Textarea::make('notes')
                            ->rows(4)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Provider')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('name'),
                        TextEntry::make('slug'),
                        TextEntry::make('provider_label')
                            ->label('Provider')
                            ->state(fn (ProviderCredential $record): string => $record->providerLabel())
                            ->badge(),
                        TextEntry::make('credential_type_label')
                            ->label('Credential type')
                            ->state(fn (ProviderCredential $record): string => $record->credentialTypeLabel())
                            ->badge(),
                        TextEntry::make('account_label'),
                        TextEntry::make('secret_summary')
                            ->label('Stored secret')
                            ->state(fn (ProviderCredential $record): string => $record->maskedSecretSummary()),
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
                TextColumn::make('provider_key')
                    ->label('Provider')
                    ->formatStateUsing(fn (string $state, ProviderCredentialCatalog $catalog): string => $catalog->providerLabel($state))
                    ->badge(),
                TextColumn::make('credential_type')
                    ->label('Credential type')
                    ->formatStateUsing(fn (string $state, ProviderCredential $record, ProviderCredentialCatalog $catalog): string => $catalog->credentialTypeLabel($record->provider_key, $state))
                    ->badge(),
                TextColumn::make('account_label')
                    ->searchable(),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
            ])
            ->filters([])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProviderCredentials::route('/'),
            'create' => CreateProviderCredential::route('/create'),
            'view' => ViewProviderCredential::route('/{record}'),
            'edit' => EditProviderCredential::route('/{record}/edit'),
        ];
    }
}
