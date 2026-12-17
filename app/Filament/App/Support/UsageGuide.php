<?php

namespace App\Filament\App\Support;

use App\Enums\CompanyModule;
use App\Filament\App\Pages\PointOfSalePage;
use App\Filament\App\Pages\RegisterExpensePage;
use App\Filament\App\Pages\WhatsAppAutomationsPage;
use App\Filament\App\Resources\Appointments\AppointmentResource;
use App\Filament\App\Resources\Clients\ClientResource;
use App\Filament\App\Resources\ExpenseCategories\ExpenseCategoryResource;
use App\Filament\App\Resources\Purchases\PurchaseResource;
use App\Filament\App\Resources\WhatsAppCampaigns\WhatsAppCampaignResource;
use App\Models\Company;
use App\Services\Company\CompanyModuleService;
use App\Support\CompanyTerminology;
use Filament\Facades\Filament;
use Illuminate\Support\Str;

enum UsageGuide: string
{
    case Client = 'novo-cliente';
    case Sale = 'venda-pdv';
    case Purchase = 'nova-compra';
    case ExpenseCategory = 'categoria-despesa';
    case Expense = 'nova-despesa';
    case Appointment = 'novo-agendamento';
    case Campaign = 'campanha-whatsapp';
    case Automations = 'automacoes-whatsapp';

    public function group(): string
    {
        return match ($this) {
            self::Client => 'Cadastros',
            self::Sale => 'Vendas',
            self::Purchase => 'Estoque',
            self::ExpenseCategory, self::Expense => 'Financeiro',
            self::Appointment => 'Agenda',
            self::Campaign, self::Automations => 'Marketing',
        };
    }

    public function title(): string
    {
        return match ($this) {
            self::Client => 'Cadastrar '.CompanyTerminology::client(capitalized: false),
            self::Sale => 'Vender no PDV',
            self::Purchase => 'Cadastrar uma compra',
            self::ExpenseCategory => 'Criar uma categoria de despesa',
            self::Expense => 'Registrar uma despesa',
            self::Appointment => 'Criar um agendamento',
            self::Campaign => 'Criar uma campanha de WhatsApp',
            self::Automations => 'Configurar automações de WhatsApp',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Client => 'Cadastre os dados de contato e confira os aceites de WhatsApp.',
            self::Sale => 'Adicione produtos, confira o carrinho e finalize a venda no ponto de venda.',
            self::Purchase => 'Veja como lançar a compra no estoque e no financeiro ou salvar um rascunho para conferir depois.',
            self::ExpenseCategory => 'Organize gastos por tipo e entenda como eles afetam o resultado gerencial.',
            self::Expense => 'Aprenda a lançar uma despesa paga ou deixar uma conta a pagar.',
            self::Appointment => 'Escolha o profissional, o serviço e o horário na agenda.',
            self::Campaign => 'Escolha o público, escreva a mensagem e programe o envio.',
            self::Automations => 'Configure mensagens de aniversário ou de reconquista de clientes.',
        };
    }

    public static function enabled(): bool
    {
        $company = Filament::getTenant();

        return $company instanceof Company
            && app(CompanyModuleService::class)->hasModule($company, CompanyModule::UsageGuides);
    }

    public function allowed(): bool
    {
        return self::enabled() && $this->canUseScreen();
    }

    /** @return list<self> */
    public static function available(): array
    {
        return self::enabled()
            ? array_values(array_filter(self::cases(), fn (self $guide): bool => $guide->canUseScreen()))
            : [];
    }

    private function canUseScreen(): bool
    {
        return match ($this) {
            self::Client => ClientResource::canCreate(),
            self::Sale => PointOfSalePage::canAccess(),
            self::Purchase => PurchaseResource::canViewAny() && PurchaseResource::canCreate(),
            self::ExpenseCategory => ExpenseCategoryResource::canViewAny() && ExpenseCategoryResource::canCreate(),
            self::Expense => RegisterExpensePage::canAccess(),
            self::Appointment => AppointmentResource::canViewAny() && AppointmentResource::canCreate(),
            self::Campaign => WhatsAppCampaignResource::canViewAny() && WhatsAppCampaignResource::canCreate(),
            self::Automations => WhatsAppAutomationsPage::canAccess(),
        };
    }

    public function url(): string
    {
        $params = ['guia' => $this->value];

        return match ($this) {
            self::Client => ClientResource::getUrl('create', $params),
            self::Sale => PointOfSalePage::getUrl($params),
            self::Purchase => PurchaseResource::getUrl('create', $params),
            self::ExpenseCategory => ExpenseCategoryResource::getUrl('create', $params),
            self::Expense => RegisterExpensePage::getUrl($params),
            self::Appointment => AppointmentResource::getUrl('create', $params),
            self::Campaign => WhatsAppCampaignResource::getUrl('create', $params),
            self::Automations => WhatsAppAutomationsPage::getUrl($params),
        };
    }

    public function matches(string $search): bool
    {
        $text = Str::lower(Str::ascii($this->group().' '.$this->title().' '.$this->description()));
        $words = preg_split('/\W+/', Str::lower(Str::ascii($search)), flags: PREG_SPLIT_NO_EMPTY);

        foreach (array_diff($words, ['como', 'faco', 'para', 'uma', 'um', 'de', 'a', 'o', 'criar', 'cadastrar']) as $word) {
            if (! str_contains($text, $word)) {
                return false;
            }
        }

        return true;
    }
}
