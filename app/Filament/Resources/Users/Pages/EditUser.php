<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('resetMultiFactorAuthentication')
                ->label('Reset MFA')
                ->requiresConfirmation()
                ->modalHeading('Reset MFA for this user?')
                ->modalDescription('This clears the current authenticator secret and recovery codes. The user will need to complete MFA setup again on the next sign-in.')
                ->visible(fn (): bool => filled($this->record->getAppAuthenticationSecret()) || filled($this->record->getAppAuthenticationRecoveryCodes()))
                ->action(function (): void {
                    $this->record->saveAppAuthenticationSecret(null);
                    $this->record->saveAppAuthenticationRecoveryCodes(null);

                    Notification::make()
                        ->success()
                        ->title('MFA reset')
                        ->body('The user must set up MFA again the next time they sign in.')
                        ->send();
                }),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        unset($data['passwordConfirmation']);

        $data['is_active'] = filter_var($data['is_active'] ?? $this->record->is_active, FILTER_VALIDATE_BOOL);

        $currentUser = Filament::auth()->user();

        if ($currentUser?->is($this->record) && ! $data['is_active']) {
            throw ValidationException::withMessages([
                'data.is_active' => 'You cannot deactivate your own account from the panel.',
            ]);
        }

        $nextRole = $data['role'] ?? $this->record->role;

        if ($this->record->isAdmin() && (($nextRole !== User::ROLE_ADMIN) || (! $data['is_active'])) && ! User::query()
            ->whereKeyNot($this->record->getKey())
            ->where('role', User::ROLE_ADMIN)
            ->where('is_active', true)
            ->exists()) {
            throw ValidationException::withMessages([
                'data.role' => 'Nodepilot must keep at least one active admin account.',
                'data.is_active' => 'Nodepilot must keep at least one active admin account.',
            ]);
        }

        return $data;
    }
}
