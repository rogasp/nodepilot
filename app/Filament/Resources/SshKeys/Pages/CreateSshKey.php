<?php

namespace App\Filament\Resources\SshKeys\Pages;

use App\Domain\Ssh\SshKeyProvisioner;
use App\Filament\Resources\SshKeys\SshKeyResource;
use Filament\Resources\Pages\CreateRecord;

class CreateSshKey extends CreateRecord
{
    protected static string $resource = SshKeyResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $provisioningMode = $data['provisioning_mode'] ?? 'generate';

        unset($data['provisioning_mode']);

        if ($provisioningMode === 'generate') {
            $generated = app(SshKeyProvisioner::class)->generate(
                slug: $data['slug'],
                algorithm: $data['algorithm'],
            );

            return array_merge($data, $generated);
        }

        $data['generated_by_system'] = false;

        return $data;
    }
}

