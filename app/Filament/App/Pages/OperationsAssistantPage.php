<?php

namespace App\Filament\App\Pages;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Filament\App\Resources\Appointments\Pages\CreateAppointment;
use App\Filament\App\Resources\Clients\Pages\CreateClient;
use App\Filament\App\Resources\WhatsAppCampaigns\Pages\CreateWhatsAppCampaign;
use App\Filament\App\Support\AssistantAction;
use App\Filament\App\Support\UsageGuide;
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
            && (static::allowedActions() !== [] || UsageGuidesPage::canAccess());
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

        if ($requestsGuide && ! UsageGuide::enabled()) {
            $this->addError('requestText', 'Os Guias de Uso não estão liberados para esta empresa.');

            return;
        }

        if ($requestsGuide) {
            $guide = match (true) {
                preg_match('/\bcategorias?\b/', $request) && str_contains($request, 'despesa') => UsageGuide::ExpenseCategory,
                preg_match('/\bcompras?\b/', $request) === 1 => UsageGuide::Purchase,
                preg_match('/\bdespesas?\b/', $request) === 1 => UsageGuide::Expense,
                default => null,
            };

            if ($guide) {
                if ($guide->allowed()) {
                    $this->redirect($guide->url());
                } else {
                    $this->addError('requestText', 'Este guia exige acesso à operação correspondente.');
                }

                return;
            }
        }

        if ($requestsGuide && $this->requestsSaleGuide($request)) {
            if (PointOfSalePage::canGuideSale()) {
                $this->redirect(PointOfSalePage::saleGuideUrl());
            } else {
                $this->addError('requestText', 'O guia de venda está disponível para usuários com acesso ao PDV.');
            }

            return;
        }

        if ($requestsGuide && preg_match('/\b(?:cadastr(?:ar|o|a|e)|registrar|incluir|adicionar|criar) (?:de )?(?:(?:um|uma|o|a|novo|nova) ){0,2}(?:clientes?|pacientes?|alunos?)\b/', $request) === 1) {
            if (CreateClient::canGuideClient()) {
                $this->redirect(CreateClient::clientGuideUrl());
            } else {
                $this->addError('requestText', 'O guia está disponível para quem tem permissão para criar cadastros de clientes.');
            }

            return;
        }

        if ($requestsGuide && $this->requestsAutomationGuide($request)) {
            if (WhatsAppAutomationsPage::canGuideAutomations()) {
                $this->redirect(WhatsAppAutomationsPage::automationGuideUrl());
            } else {
                $this->addError('requestText', 'O guia de automações está disponível para quem pode editar as automações do WhatsApp.');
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

        if ($allowed === []) {
            $this->addError('requestText', 'Descreva o guia que deseja abrir.');

            return;
        }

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

        $this->redirect($action->draftUrl($token));
    }

    private function requestsSaleGuide(string $text): bool
    {
        return preg_match('/\b(?:pdv|ponto de venda)\b/', $text) === 1
            && preg_match('/\b(?:vendas?|vend[ea]r?|us[ae]r?|mexe[r]?)\b/', $text) === 1;
    }

    private function requestsAutomationGuide(string $text): bool
    {
        return preg_match('/\bautomac(?:ao|oes)\b/', $text) === 1
            || (preg_match('/\b(?:aniversarios?|reconquista|quem sumiu)\b/', $text) === 1
                && preg_match('/\bcampanhas?\b/', $text) !== 1);
    }

    private function company(): Company
    {
        $company = Filament::getTenant();
        abort_unless($company instanceof Company && (int) $company->getKey() === $this->companyId && static::canAccess(), 403);

        return $company;
    }
}
