<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Filament\Resources\Servers\ServerResource;
use Filament\Resources\Pages\CreateRecord;

class CreateServer extends CreateRecord
{
    protected static string $resource = ServerResource::class;

    /**
     * @var array<string, string>|null
     */
    public ?array $inlineGeneratedSshKeyReveal = null;
}
