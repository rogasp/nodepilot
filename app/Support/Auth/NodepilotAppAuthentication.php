<?php

namespace App\Support\Auth;

use App\Support\Auth\Actions\SetUpNodepilotAppAuthenticationAction;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\Actions\DisableAppAuthenticationAction;
use Filament\Auth\MultiFactor\App\Actions\RegenerateAppAuthenticationRecoveryCodesAction;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;

class NodepilotAppAuthentication extends AppAuthentication
{
    public function verifySetupCode(string $code, string $secret): bool
    {
        return (bool) $this->google2FA->verifyKey($secret, $code, $this->getCodeWindow());
    }

    /**
     * @return array<Action>
     */
    public function getActions(): array
    {
        $user = Filament::auth()->user();

        return [
            SetUpNodepilotAppAuthenticationAction::make($this)
                ->hidden(fn (): bool => $this->isEnabled($user)),
            RegenerateAppAuthenticationRecoveryCodesAction::make($this)
                ->visible(fn (): bool => $this->isEnabled($user) && $this->isRecoverable() && $this->canRegenerateRecoveryCodes()),
            DisableAppAuthenticationAction::make($this)
                ->visible(fn (): bool => $this->isEnabled($user)),
        ];
    }
}
