<?php

namespace App\Filament\App\Pages;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Filament\App\Resources\Appointments\Pages\CreateAppointment;
use App\Filament\App\Resources\WhatsAppCampaigns\Pages\CreateWhatsAppCampaign;
use App\Filament\App\Support\AssistantAction;
use App\Models\Company;
use App\Services\AI\CompanyAIService;
use App\Services\AI\OperationsAssistantService;
use App\Services\Company\CompanyModuleService;
use App\Support\CurrentCompanyAccess;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Throwable;

class OperationsAssistantPage extends Page
{
    protected static ?string $slug = 'assistente-ia';

    protected static ?string $title = 'Assistente IA';

    protected static ?int $navigationSort = 5;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected string $view = 'filament.app.pages.operations-assistant';

    #[Locked]
    public int $companyId;

    #[Locked]
    public ?string $selectedAction = null;

    public string $requestText = '';

    public static function canAccess(): bool
    {
        $company = Filament::getTenant();

        return $company instanceof Company
            && app(CompanyModuleService::class)->hasModule($company, CompanyModule::AiAssistant)
            && (static::allowedActions() !== [] || PointOfSalePage::canGuideSale()
                || CreateAppointment::canGuideAppointment() || CreateWhatsAppCampaign::canGuideCampaign());
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->companyId = (int) Filament::getTenant()->getKey();
    }

    /** @return list<AssistantAction> */
    public static function allowedActions(): array
    {
        return array_values(array_filter(AssistantAction::cases(), fn (AssistantAction $action): bool => $action->isAllowed()));
    }

    #[Computed]
    public function configured(): bool
    {
        return app(CompanyAIService::class)->configuredFor($this->company());
    }

    public function chooseAction(?string $operation = null): void
    {
        $this->company();
        if ($operation !== null) {
            abort_unless(in_array(AssistantAction::tryFrom($operation), static::allowedActions(), true), 403);
        }

        $this->resetValidation('requestText');
        $this->selectedAction = $operation;
    }

    public function prepare(OperationsAssistantService $assistant): void
    {
        $company = $this->company();
        $allowed = array_column(static::allowedActions(), 'value');
        abort_unless($this->selectedAction === null || in_array($this->selectedAction, $allowed, true), 403);

        $validated = $this->validate([
            'requestText' => ['required', 'string', 'max:2500'],
        ], attributes: ['requestText' => 'pedido']);

        $request = Str::lower(Str::ascii($validated['requestText']));
        $requestsGuide = $this->selectedAction === null
            && preg_match('/\b(?:como|ensin\w*|gui[ae]\w*|aprend\w*|tutorial|passo a passo)\b/', $request) === 1;

        if ($requestsGuide && $this->requestsSaleGuide($request)) {
            if (PointOfSalePage::canGuideSale()) {
                $this->redirect(PointOfSalePage::saleGuideUrl());
            } else {
                $this->addError('requestText', 'O guia de venda está disponível para usuários com acesso ao PDV.');
            }

            return;
        }

        if ($requestsGuide && preg_match('/\b(?:campanhas?|marketing)\b/', $request) === 1) {
            if (CreateWhatsAppCampaign::canGuideCampaign()) {
                $this->redirect(CreateWhatsAppCampaign::campaignGuideUrl());
            } else {
                $this->addError('requestText', 'O guia de campanhas está disponível para quem pode criar campanhas no Marketing.');
            }

            return;
        }

        if ($requestsGuide && preg_match('/\b(?:agendamentos?|agendar|marcar (?:um )?horario)\b/', $request) === 1) {
            if (CreateAppointment::canGuideAppointment()) {
                $this->redirect(CreateAppointment::appointmentGuideUrl());
            } else {
                $this->addError('requestText', 'O guia de agendamento está disponível para quem pode criar agendamentos.');
            }

            return;
        }

        abort_unless($allowed !== [], 403);

        if (! $this->configured) {
            $this->addError('requestText', 'Configure o provedor, o modelo e a chave de IA da empresa para preparar formulários.');

            return;
        }

        try {
            $draft = $assistant->prepare(
                $company,
                $validated['requestText'],
                $allowed,
                $this->selectedAction,
                CurrentCompanyAccess::allows(CompanyPermission::ViewClientContacts),
                CurrentCompanyAccess::allows(CompanyPermission::ViewProductCosts),
            );
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable) {
            $this->addError('requestText', 'A IA da empresa não conseguiu preparar o formulário. Tente novamente em instantes.');

            return;
        }

        $action = AssistantAction::from($draft['action']);
        abort_unless($action->isAllowed(), 403);

        $token = (string) Str::uuid();
        $now = now()->timestamp;
        $drafts = array_filter(session()->get('assistant_drafts', []), fn (array $entry): bool => $entry['expires_at'] > $now);
        $drafts[$token] = [
            ...$draft,
            'company_id' => $this->companyId,
            'user_id' => auth()->id(),
            'expires_at' => $now + 600,
        ];
        session()->put('assistant_drafts', array_slice($drafts, -10, preserve_keys: true));

        $this->redirect($action->resource()::getUrl('create', ['assistant' => $token]));
    }

    private function requestsSaleGuide(string $text): bool
    {
        return preg_match('/\b(?:pdv|ponto de venda)\b/', $text) === 1
            && preg_match('/\b(?:vendas?|vend[ea]r?|us[ae]r?|mexe[r]?)\b/', $text) === 1;
    }

    private function company(): Company
    {
        $company = Filament::getTenant();
        abort_unless($company instanceof Company && (int) $company->getKey() === $this->companyId && static::canAccess(), 403);

        return $company;
    }
}
