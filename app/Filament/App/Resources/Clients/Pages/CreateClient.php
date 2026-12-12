<?php

namespace App\Filament\App\Resources\Clients\Pages;

use App\Filament\App\Concerns\FillsFromOperationsAssistant;
use App\Filament\App\Resources\Clients\ClientResource;
use App\Filament\App\Resources\Pages\CreateRecord;
use App\Filament\App\Support\UsageGuide;
use App\Models\Company;
use App\Models\UsageGuideProgress;
use App\Services\Client\ClientService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Component;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

class CreateClient extends CreateRecord
{
    use FillsFromOperationsAssistant;

    protected static string $resource = ClientResource::class;

    protected string $view = 'filament.app.resources.clients.create-client';

    #[Locked]
    public ?string $clientGuideProgress = null;

    public static function canGuideClient(): bool
    {
        return UsageGuide::Client->allowed();
    }

    public static function clientGuideUrl(): string
    {
        return UsageGuide::Client->url();
    }

    public function mount(): void
    {
        parent::mount();

        if (request()->query('guia') === UsageGuide::Client->value && static::canGuideClient()) {
            $this->startClientGuide();
        }
    }

    public function hydrate(): void
    {
        parent::hydrate();

        if ($this->clientGuideProgress !== null && ! static::canGuideClient()) {
            $this->closeClientGuide();
        }
    }

    public function startClientGuide(): void
    {
        abort_unless(static::canGuideClient(), 403);

        $this->clientGuideProgress = 'details';
        UsageGuideProgress::start(UsageGuide::Client);
    }

    public function closeClientGuide(): void
    {
        $this->clientGuideProgress = null;
        $this->dispatch('client-guide-closed');
    }

    protected function beforeFill(): void
    {
        if ($this->clientGuideProgress !== null) {
            $this->clientGuideProgress = 'details';
        }
    }

    #[Computed]
    public function clientGuideStep(): ?string
    {
        if ($this->clientGuideProgress === null) {
            return null;
        }

        return blank($this->data['name'] ?? null) || blank($this->data['phone'] ?? null)
            ? 'contact'
            : $this->clientGuideProgress;
    }

    public function advanceClientGuide(): void
    {
        abort_unless(static::canGuideClient(), 403);

        $this->clientGuideProgress = match ($this->clientGuideStep) {
            'details' => 'preferences',
            'preferences' => 'review',
            default => $this->clientGuideProgress,
        };

        unset($this->clientGuideStep);
    }

    protected function getCreateFormAction(): Action
    {
        $action = parent::getCreateFormAction();

        return $this->clientGuideProgress === null
            ? $action
            : $action->extraAttributes(['data-client-guide-target' => 'review']);
    }

    public function getFormActionsContentComponent(): Component
    {
        $actions = parent::getFormActionsContentComponent();

        return $this->clientGuideProgress === null ? $actions : $actions->id('client-guide-review');
    }

    protected function afterCreate(): void
    {
        if ($this->clientGuideProgress === 'review') {
            UsageGuideProgress::complete(UsageGuide::Client);
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return $this->clientGuideProgress === 'review'
            ? 'Guia concluído. Cadastro criado.'
            : parent::getCreatedNotificationTitle();
    }

    protected function handleRecordCreation(array $data): Model
    {
        /** @var Company $company */
        $company = Filament::getTenant();

        return app(ClientService::class)->create($company, $data);
    }

    protected function getRedirectUrl(): string
    {
        $company = Filament::getTenant();
        $resource = static::getResource();

        if (
            $company instanceof Company
            && $company->usesClinicalChart()
            && $resource::hasPage('view')
            && $resource::canView($this->getRecord())
        ) {
            return $this->getResourceUrl('view', $this->getRedirectUrlParameters());
        }

        if ($resource::hasPage('edit') && $resource::canEdit($this->getRecord())) {
            return $this->getResourceUrl('edit', $this->getRedirectUrlParameters());
        }

        return $this->getResourceUrl(parameters: $this->getRedirectUrlParameters());
    }
}
