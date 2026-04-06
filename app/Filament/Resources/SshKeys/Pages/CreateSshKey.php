<?php

namespace App\Filament\Resources\SshKeys\Pages;

use App\Domain\Ssh\SshKeyProvisioner;
use App\Filament\Resources\SshKeys\SshKeyResource;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Events\RecordCreated;
use Filament\Resources\Events\RecordSaved;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Facades\FilamentView;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\Event;
use Throwable;

class CreateSshKey extends CreateRecord
{
    protected static string $resource = SshKeyResource::class;

    protected static bool $canCreateAnother = false;

    /**
     * @var array<string, string>|null
     */
    public ?array $generatedKeyReveal = null;

    protected function hasGeneratedKeyReveal(): bool
    {
        return filled($this->generatedKeyReveal['private_key'] ?? null);
    }

    public function create(bool $another = false): void
    {
        if ($this->hasGeneratedKeyReveal() && $this->record) {
            $this->generatedKeyReveal = null;

            $redirectUrl = static::getResource()::getUrl('view', ['record' => $this->record]);

            $this->redirect($redirectUrl, navigate: FilamentView::hasSpaMode($redirectUrl));

            return;
        }

        if ($this->isCreating) {
            return;
        }

        $this->isCreating = true;

        $this->authorizeAccess();

        try {
            $this->beginDatabaseTransaction();

            $this->callHook('beforeValidate');

            $data = $this->form->getState();

            $this->callHook('afterValidate');

            $data = $this->mutateFormDataBeforeCreate($data);

            $this->callHook('beforeCreate');

            $this->record = $this->handleRecordCreation($data);

            $this->form->model($this->getRecord())->saveRelationships();

            $this->callHook('afterCreate');
            Event::dispatch(RecordCreated::class, ['record' => $this->record, 'data' => $data, 'page' => $this]);
            Event::dispatch(RecordSaved::class, ['record' => $this->record, 'data' => $data, 'page' => $this]);
        } catch (Halt $exception) {
            $exception->shouldRollbackDatabaseTransaction()
                ? $this->rollBackDatabaseTransaction()
                : $this->commitDatabaseTransaction();

            $this->isCreating = false;

            return;
        } catch (Throwable $exception) {
            $this->rollBackDatabaseTransaction();

            $this->isCreating = false;

            throw $exception;
        }

        $this->commitDatabaseTransaction();

        $this->rememberData();

        $this->getCreatedNotification()?->send();

        if ($this->hasGeneratedKeyReveal()) {
            $this->isCreating = false;

            return;
        }

        $redirectUrl = $this->getRedirectUrl();

        $this->redirect($redirectUrl, navigate: FilamentView::hasSpaMode($redirectUrl));
    }

    protected function getCreateFormAction(): Action
    {
        $action = parent::getCreateFormAction();

        if ($this->hasGeneratedKeyReveal()) {
            $action->label('I stored the private key');
        }

        return $action;
    }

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

            $this->generatedKeyReveal = [
                'fingerprint' => $generated['fingerprint'],
                'public_key' => $generated['public_key'],
                'private_key' => $generated['private_key'],
            ];

            unset($generated['private_key']);

            return array_merge($data, $generated);
        }

        $data['generated_by_system'] = false;

        return $data;
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        if ($this->hasGeneratedKeyReveal()) {
            return 'SSH key created. Copy the private key now.';
        }

        return parent::getCreatedNotificationTitle();
    }
}

