<?php

namespace App\Filament\Resources\SshKeys\Pages;

use App\Filament\Resources\SshKeys\SshKeyResource;
use Filament\Resources\Pages\CreateRecord;

class CreateSshKey extends CreateRecord
{
    protected static string $resource = SshKeyResource::class;
}
