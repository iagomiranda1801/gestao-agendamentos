<?php

namespace App\Filament\App\Resources\WhatsAppCampaigns\Pages;

use App\Enums\WhatsAppCampaignAudience;
use App\Enums\WhatsAppCampaignStatus;
use App\Filament\App\Resources\Pages\CreateRecord;
use App\Filament\App\Resources\WhatsAppCampaigns\WhatsAppCampaignResource;
use App\Filament\App\Support\UsageGuide;
use App\Models\Company;
use App\Models\UsageGuideProgress;
use App\Services\WhatsApp\Campaigns\WhatsAppCampaignService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Component;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

class CreateWhatsAppCampaign extends CreateRecord
{
    protected static string $resource = WhatsAppCampaignResource::class;

    protected string $view = 'filament.app.resources.whats-app-campaigns.create-whats-app-campaign';

    #[Locked]
    public bool $campaignGuideActive = false;

    #[Locked]
    public string $campaignGuideProgress = 'audience';

    public static function canGuideCampaign(): bool
    {
        return UsageGuide::Campaign->allowed();
    }

    public static function campaignGuideUrl(): string
    {
        return UsageGuide::Campaign->url();
    }

    public function mount(): void
    {
        parent::mount();

        if (request()->query('guia') === UsageGuide::Campaign->value && static::canGuideCampaign()) {
            $this->startCampaignGuide();
        }
    }

    public function hydrate(): void
    {
        parent::hydrate();

        if ($this->campaignGuideActive && ! static::canGuideCampaign()) {
            $this->closeCampaignGuide();
        }
    }

    public function startCampaignGuide(): void
    {
        abort_unless(static::canGuideCampaign(), 403);

        $this->campaignGuideActive = true;
        UsageGuideProgress::start(UsageGuide::Campaign);
    }

    public function closeCampaignGuide(): void
    {
        $this->reset('campaignGuideActive', 'campaignGuideProgress');
        $this->dispatch('campaign-guide-closed');
    }

    protected function afterFill(): void
    {
        $this->reset('campaignGuideProgress');
    }

    #[Computed]
    public function campaignGuideStep(): ?string
    {
        if (! $this->campaignGuideActive) {
            return null;
        }

        return match (true) {
            $this->campaignGuideProgress === 'audience', ! $this->audienceConfigured() => 'audience',
            $this->campaignGuideProgress === 'message', blank($this->data['message_template'] ?? null) => 'message',
            $this->campaignGuideProgress === 'delivery', ! $this->deliveryConfigured() => 'delivery',
            default => 'review',
        };
    }

    #[Computed]
    public function canAdvanceCampaignGuide(): bool
    {
        return match ($this->campaignGuideStep) {
            'audience' => $this->audienceConfigured(),
            'message' => filled($this->data['message_template'] ?? null),
            'delivery' => $this->deliveryConfigured(),
            default => false,
        };
    }

    public function advanceCampaignGuide(): void
    {
        if (! $this->canAdvanceCampaignGuide) {
            return;
        }

        $this->campaignGuideProgress = match ($this->campaignGuideStep) {
            'audience' => 'message',
            'message' => 'delivery',
            'delivery' => 'review',
        };

        unset($this->campaignGuideStep, $this->canAdvanceCampaignGuide);
    }

    protected function getCreateFormAction(): Action
    {
        $action = parent::getCreateFormAction();

        if ($this->campaignGuideActive) {
            $action->label($this->campaignSubmitLabel())
                ->extraAttributes(['data-campaign-guide-target' => 'review']);
        }

        return $action;
    }

    public function getFormActionsContentComponent(): Component
    {
        $actions = parent::getFormActionsContentComponent();

        return $this->campaignGuideActive ? $actions->id('campaign-guide-review') : $actions;
    }

    public function campaignSubmitLabel(): string
    {
        return ($this->data['delivery_type'] ?? null) === 'scheduled' ? 'Agendar campanha' : 'Colocar na fila de envio';
    }

    protected function afterCreate(): void
    {
        if ($this->campaignGuideActive) {
            UsageGuideProgress::complete(UsageGuide::Campaign);
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        if (! $this->campaignGuideActive) {
            return parent::getCreatedNotificationTitle();
        }

        return $this->getRecord()->status === WhatsAppCampaignStatus::Scheduled
            ? 'Guia concluído. Campanha agendada.'
            : 'Guia concluído. Campanha colocada na fila.';
    }

    private function audienceConfigured(): bool
    {
        return match ($this->data['audience_type'] ?? null) {
            WhatsAppCampaignAudience::OptedInActiveClients->value => true,
            WhatsAppCampaignAudience::SelectedClients->value => filled($this->data['selected_client_ids'] ?? null),
            WhatsAppCampaignAudience::InactiveSinceDays->value => filled($this->data['inactive_since_days'] ?? null),
            default => false,
        };
    }

    private function deliveryConfigured(): bool
    {
        return match ($this->data['delivery_type'] ?? null) {
            'now' => true,
            'scheduled' => filled($this->data['scheduled_at'] ?? null),
            default => false,
        };
    }

    protected function handleRecordCreation(array $data): Model
    {
        /** @var Company $company */
        $company = Filament::getTenant();

        $campaigns = app(WhatsAppCampaignService::class);
        $campaign = $campaigns->create($company, auth()->user(), $data);

        if (($data['delivery_type'] ?? 'now') === 'scheduled') {
            $campaigns->prepareRecipients($company, $campaign);
            $campaigns->schedule($company, $campaign, $data['scheduled_at']);
        } else {
            $campaigns->sendNow($company, $campaign);
        }

        return $campaign;
    }
}
