<?php

namespace App\Enums;

use App\Models\Company;
use App\Services\Company\CompanyModuleService;

enum CompanyPermission: string
{
    public const ACCESS_VERSION = 3;

    case ViewAppointments = 'agenda.agendamentos.visualizar';
    case CreateAppointments = 'agenda.agendamentos.cadastrar';
    case EditAppointments = 'agenda.agendamentos.editar';
    case CancelAppointments = 'agenda.agendamentos.cancelar';
    case StartAppointments = 'agenda.agendamentos.iniciar';
    case CompleteAppointments = 'agenda.agendamentos.finalizar';
    case ManageScheduleBlocks = 'agenda.bloqueios.gerenciar';
    case ManageSchedulingSettings = 'agenda.configuracoes.editar';
    case CreatePayables = 'financeiro.contas_pagar.cadastrar';
    case EditPayables = 'financeiro.contas_pagar.editar';
    case CancelPayables = 'financeiro.contas_pagar.cancelar';
    case RegisterFinancialPayments = 'financeiro.pagamentos.registrar';
    case ReverseFinancialPayments = 'financeiro.pagamentos.estornar';
    case ManageCash = 'financeiro.caixa.operar';
    case ManageFinancialSettings = 'financeiro.configuracoes.editar';
    case ManageExpenseCategories = 'financeiro.categorias.editar';
    case ViewFinancialReports = 'financeiro.relatorios.visualizar';
    case ExportFinancialReports = 'financeiro.relatorios.exportar';
    case ManageServiceOrders = 'manage_service_orders';
    case ManagePatients = 'manage_patients';
    case ManageAppointments = 'manage_appointments';
    case ViewClinicalAlerts = 'view_clinical_alerts';
    case ViewClinicalRecords = 'view_clinical_records';
    case WriteClinicalRecords = 'write_clinical_records';
    case FinalizeClinicalRecords = 'finalize_clinical_records';
    case AddClinicalAddenda = 'add_clinical_addenda';
    case ManageTreatmentPlans = 'manage_treatment_plans';
    case ViewTreatmentPrices = 'view_treatment_prices';
    case ViewFinancial = 'view_financial';
    case ManagePermissions = 'manage_permissions';
    case ViewOrders = 'view_orders';
    case ManageOrders = 'manage_orders';
    case KitchenOrders = 'kitchen_orders';
    case ViewClients = 'cadastros.clientes.visualizar';
    case CreateClients = 'cadastros.clientes.cadastrar';
    case EditClients = 'cadastros.clientes.editar';
    case DeactivateClients = 'cadastros.clientes.inativar';
    case ExportClients = 'cadastros.clientes.exportar';
    case ViewClientContacts = 'cadastros.clientes.ver_contato';
    case ViewServices = 'cadastros.servicos.visualizar';
    case ManageServices = 'cadastros.servicos.gerenciar';
    case ViewServicePrices = 'cadastros.servicos.ver_valores';
    case ViewProfessionals = 'cadastros.profissionais.visualizar';
    case ManageProfessionals = 'cadastros.profissionais.gerenciar';
    case ViewTattooRequests = 'agenda.solicitacoes.visualizar';
    case ManageTattooRequests = 'agenda.solicitacoes.gerenciar';
    case ViewTattooAiConversations = 'agenda.ia_tatuagem.visualizar';
    case ManageTattooAiConversations = 'agenda.ia_tatuagem.assumir';
    case ManageClinicalSettings = 'clinico.configuracoes.editar';
    case ViewProducts = 'estoque.produtos.visualizar';
    case ManageProducts = 'estoque.produtos.gerenciar';
    case ViewProductCosts = 'estoque.produtos.ver_custo';
    case ManageSuppliers = 'estoque.fornecedores.gerenciar';
    case CreatePurchases = 'estoque.compras.lancar';
    case CancelPurchases = 'estoque.compras.cancelar';
    case ImportNfe = 'estoque.compras.importar_nfe';
    case CreateStockAdjustments = 'estoque.ajustes.lancar';
    case ViewStockMovements = 'estoque.movimentacoes.visualizar';
    case ViewInventory = 'estoque.posicao.visualizar';
    case ViewSales = 'vendas.vendas.visualizar';
    case SellAtPos = 'vendas.pdv.vender';
    case ApplySaleDiscount = 'vendas.pdv.desconto';
    case CancelSales = 'vendas.vendas.cancelar';
    case CancelOrders = 'pedidos.pedidos.cancelar';
    case DeleteOrders = 'pedidos.pedidos.excluir';
    case OperateFloor = 'pedidos.comandas.operar';
    case CloseFloorTabs = 'pedidos.comandas.fechar';
    case ManageOnlineMenu = 'pedidos.cardapio.gerenciar';
    case ManageMenuCategories = 'pedidos.categorias.gerenciar';
    case ManageDiningTables = 'pedidos.mesas.gerenciar';
    case ManageOrderSettings = 'pedidos.configuracoes.editar';
    case ViewReceivables = 'financeiro.contas_receber.visualizar';
    case ManageReceivables = 'financeiro.contas_receber.gerenciar';
    case ManageFinancialAccounts = 'financeiro.contas.gerenciar';
    case ManageTransfers = 'financeiro.transferencias.gerenciar';
    case ViewDre = 'financeiro.dre.visualizar';
    case ViewCashFlow = 'financeiro.fluxo_caixa.visualizar';
    case ManageWhatsAppInstances = 'whatsapp.instancias.gerenciar';
    case ViewWhatsAppConversations = 'whatsapp.conversas.visualizar';
    case TakeOverWhatsAppConversations = 'whatsapp.conversas.assumir';
    case ManageWhatsAppFlows = 'whatsapp.fluxos.editar';
    case ManageCampaigns = 'marketing.campanhas.gerenciar';
    case SendCampaigns = 'marketing.campanhas.enviar';
    case ManageWhatsAppContacts = 'marketing.contatos.gerenciar';
    case ImportWhatsAppContacts = 'marketing.contatos.importar';
    case ManageAutomations = 'marketing.automacoes.editar';
    case ViewLapsedClients = 'marketing.clientes_sumidos.visualizar';
    case ViewServiceOrders = 'assistencia.ordens.visualizar';
    case ManageDeviceCompatibility = 'assistencia.compatibilidade.gerenciar';
    case ViewDashboard = 'configuracoes.painel.visualizar';
    case ManageCompanyProfile = 'configuracoes.empresa.editar';
    case ManageIntegrations = 'configuracoes.integracoes.editar';
    case ManageSubscription = 'configuracoes.assinatura.gerenciar';

    /** @return list<self> */
    public static function defaultsForRole(CompanyRole $role): array
    {
        $legacy = match ($role) {
            CompanyRole::Accountant => [self::ViewFinancial],
            CompanyRole::CompanyAdmin => [
                self::ManageServiceOrders,
                self::ManagePatients,
                self::ManageAppointments,
                self::ViewClinicalAlerts,
                self::ViewClinicalRecords,
                self::WriteClinicalRecords,
                self::FinalizeClinicalRecords,
                self::AddClinicalAddenda,
                self::ManageTreatmentPlans,
                self::ViewTreatmentPrices,
                self::ViewFinancial,
                self::ManagePermissions,
                self::ViewOrders,
                self::ManageOrders,
                self::KitchenOrders,
            ],
            CompanyRole::Manager => [
                self::ManageServiceOrders,
                self::ManagePatients,
                self::ManageAppointments,
                self::ManageTreatmentPlans,
                self::ViewTreatmentPrices,
                self::ViewFinancial,
                self::ViewOrders,
                self::ManageOrders,
                self::KitchenOrders,
            ],
            CompanyRole::Receptionist => [
                self::ManageServiceOrders,
                self::ManagePatients,
                self::ManageAppointments,
                self::ViewTreatmentPrices,
                self::ViewOrders,
                self::KitchenOrders,
            ],
            CompanyRole::Dentist => [
                self::ManagePatients,
                self::ManageAppointments,
                self::ViewClinicalAlerts,
                self::ViewClinicalRecords,
                self::WriteClinicalRecords,
                self::FinalizeClinicalRecords,
                self::AddClinicalAddenda,
                self::ManageTreatmentPlans,
            ],
            CompanyRole::Employee => [
                self::ManageServiceOrders,
                self::KitchenOrders,
            ],
        };

        $agendaManagement = [self::ViewAppointments, self::CreateAppointments, self::EditAppointments,
            self::CancelAppointments, self::StartAppointments, self::CompleteAppointments, self::ManageScheduleBlocks];
        $financeManagement = [self::CreatePayables, self::EditPayables, self::CancelPayables,
            self::RegisterFinancialPayments, self::ReverseFinancialPayments, self::ManageCash,
            self::ManageExpenseCategories, self::ViewFinancialReports, self::ExportFinancialReports];

        $granular = match ($role) {
            CompanyRole::CompanyAdmin => [...$agendaManagement, ...$financeManagement, self::ManageSchedulingSettings, self::ManageFinancialSettings],
            CompanyRole::Manager => [...$agendaManagement, ...$financeManagement],
            CompanyRole::Receptionist => [...$agendaManagement, self::RegisterFinancialPayments, self::ReverseFinancialPayments, self::ManageCash],
            CompanyRole::Accountant => [self::ViewFinancialReports, self::ExportFinancialReports],
            CompanyRole::Employee, CompanyRole::Dentist => [self::ViewAppointments, self::StartAppointments, self::CompleteAppointments, self::RegisterFinancialPayments],
        };

        return array_values(array_unique([...$legacy, ...$granular, ...self::v3DefaultsForRole($role)], SORT_REGULAR));
    }

    /** @return list<self> */
    public static function v3DefaultsForRole(CompanyRole $role): array
    {
        $cadastros = [self::ViewClients, self::CreateClients, self::EditClients, self::DeactivateClients, self::ExportClients, self::ViewClientContacts, self::ViewServices, self::ManageServices, self::ViewServicePrices, self::ViewProfessionals, self::ManageProfessionals];
        $agenda = [self::ViewTattooRequests, self::ManageTattooRequests, self::ViewTattooAiConversations, self::ManageTattooAiConversations];
        $stock = [self::ViewProducts, self::ManageProducts, self::ViewProductCosts, self::ManageSuppliers, self::CreatePurchases, self::CancelPurchases, self::ImportNfe, self::CreateStockAdjustments, self::ViewStockMovements, self::ViewInventory];
        $sales = [self::ViewSales, self::SellAtPos, self::ApplySaleDiscount, self::CancelSales];
        $orders = [self::CancelOrders, self::DeleteOrders, self::OperateFloor, self::CloseFloorTabs, self::ManageOnlineMenu, self::ManageMenuCategories, self::ManageDiningTables, self::ManageOrderSettings];
        $finance = [self::ViewReceivables, self::ManageReceivables, self::ManageFinancialAccounts, self::ManageTransfers, self::ViewDre, self::ViewCashFlow];
        $whatsapp = [self::ManageWhatsAppInstances, self::ViewWhatsAppConversations, self::TakeOverWhatsAppConversations, self::ManageWhatsAppFlows];
        $marketing = [self::ManageCampaigns, self::SendCampaigns, self::ManageWhatsAppContacts, self::ImportWhatsAppContacts, self::ManageAutomations, self::ViewLapsedClients];
        $assistencia = [self::ViewServiceOrders, self::ManageDeviceCompatibility];

        return match ($role) {
            CompanyRole::CompanyAdmin => [...$cadastros, ...$agenda, ...$stock, ...$sales, ...$orders, ...$finance, ...$whatsapp, ...$marketing, ...$assistencia, self::ManageClinicalSettings, self::ViewDashboard, self::ManageCompanyProfile, self::ManageIntegrations, self::ManageSubscription],
            CompanyRole::Manager => [...$cadastros, ...$agenda, ...$stock, ...$sales, ...$orders, ...$finance, ...$whatsapp, ...$marketing, ...$assistencia, self::ViewDashboard, self::ManageCompanyProfile],
            CompanyRole::Receptionist => [self::ViewClients, self::CreateClients, self::EditClients, self::ExportClients, self::ViewClientContacts, self::ViewServices, self::ViewServicePrices, self::ViewProfessionals, ...$agenda, self::ViewSales, self::SellAtPos, self::CancelOrders, self::OperateFloor, self::CloseFloorTabs, self::ViewWhatsAppConversations, self::TakeOverWhatsAppConversations, self::ViewLapsedClients, self::ViewDashboard],
            CompanyRole::Dentist => [self::ViewClients, self::EditClients, self::ViewClientContacts, self::ViewServices, self::ViewServicePrices, self::ViewProfessionals, self::ViewDashboard],
            CompanyRole::Employee => [self::OperateFloor, self::ViewServiceOrders, self::ViewDashboard],
            CompanyRole::Accountant => [self::ViewReceivables, self::ViewDre, self::ViewCashFlow, self::ViewProducts, self::ViewInventory, self::ViewStockMovements, self::ViewDashboard],
        };
    }

    public function catalogVersion(): int
    {
        return str_starts_with($this->value, 'cadastros.')
            || str_starts_with($this->value, 'pedidos.')
            || str_starts_with($this->value, 'estoque.')
            || str_starts_with($this->value, 'vendas.')
            || str_starts_with($this->value, 'whatsapp.')
            || str_starts_with($this->value, 'marketing.')
            || str_starts_with($this->value, 'assistencia.')
            || str_starts_with($this->value, 'configuracoes.')
            || str_starts_with($this->value, 'clinico.')
            || in_array($this->value, ['agenda.solicitacoes.visualizar', 'agenda.solicitacoes.gerenciar', 'agenda.ia_tatuagem.visualizar', 'agenda.ia_tatuagem.assumir', 'financeiro.contas_receber.visualizar', 'financeiro.contas_receber.gerenciar', 'financeiro.contas.gerenciar', 'financeiro.transferencias.gerenciar', 'financeiro.dre.visualizar', 'financeiro.fluxo_caixa.visualizar'], true)
            ? 3
            : 1;
    }

    public function module(): ?CompanyModule
    {
        if ($this === self::ViewTattooAiConversations || $this === self::ManageTattooAiConversations) {
            return CompanyModule::WhatsApp;
        }
        if (str_starts_with($this->value, 'agenda.')) {
            return CompanyModule::Scheduling;
        }
        if (str_starts_with($this->value, 'financeiro.') || $this === self::ViewFinancial) {
            return CompanyModule::Finance;
        }
        if (str_starts_with($this->value, 'estoque.')) {
            return CompanyModule::Stock;
        }
        if (str_starts_with($this->value, 'vendas.')) {
            return CompanyModule::Sales;
        }
        if (str_starts_with($this->value, 'pedidos.')) {
            return CompanyModule::Orders;
        }
        if (str_starts_with($this->value, 'whatsapp.')) {
            return CompanyModule::WhatsApp;
        }
        if (str_starts_with($this->value, 'marketing.')) {
            return CompanyModule::Marketing;
        }
        if (str_starts_with($this->value, 'assistencia.')) {
            return CompanyModule::ServiceOrders;
        }
        if (str_starts_with($this->value, 'clinico.')) {
            return CompanyModule::ClinicalRecords;
        }

        return match ($this) {
            self::ManageServiceOrders => CompanyModule::ServiceOrders,
            self::ManageAppointments => CompanyModule::Scheduling,
            self::ViewClinicalAlerts, self::ViewClinicalRecords, self::WriteClinicalRecords,
            self::FinalizeClinicalRecords, self::AddClinicalAddenda, self::ManageTreatmentPlans,
            self::ViewTreatmentPrices => CompanyModule::ClinicalRecords,
            self::ViewOrders, self::ManageOrders, self::KitchenOrders => CompanyModule::Orders,
            default => null,
        };
    }

    /** @return array<string, string> */
    public static function availableOptions(Company $company): array
    {
        return array_filter(self::options(), function (string $key) use ($company): bool {
            $permission = self::from($key);

            return $permission !== self::ManageAppointments
                && ($permission->module() === null || app(CompanyModuleService::class)->hasModule($company, $permission->module()));
        }, ARRAY_FILTER_USE_KEY);
    }

    public function groupKey(): string
    {
        if (str_starts_with($this->value, 'cadastros.clientes.') || $this === self::ManagePatients) {
            return 'clients';
        }
        if (str_starts_with($this->value, 'cadastros.servicos.')) {
            return 'services';
        }
        if (str_starts_with($this->value, 'cadastros.profissionais.')) {
            return 'professionals';
        }
        if (str_starts_with($this->value, 'configuracoes.') || $this === self::ManagePermissions) {
            return 'settings';
        }
        if (str_starts_with($this->value, 'clinico.')) {
            return 'clinical';
        }
        if (str_starts_with($this->value, 'assistencia.')) {
            return 'service_orders';
        }

        return match ($this) {
            self::ManagePatients => 'clients',
            self::ViewClinicalAlerts, self::ViewClinicalRecords, self::WriteClinicalRecords,
            self::FinalizeClinicalRecords, self::AddClinicalAddenda, self::ManageTreatmentPlans,
            self::ViewTreatmentPrices => 'clinical',
            self::ManageServiceOrders => 'service_orders',
            self::ViewOrders, self::ManageOrders, self::KitchenOrders => 'orders',
            self::ManagePermissions => 'settings',
            default => $this->module()?->value ?? 'other',
        };
    }

    public function groupLabel(): string
    {
        return match ($this->groupKey()) {
            'scheduling' => 'Agenda',
            'clients' => 'Clientes',
            'services' => 'Serviços',
            'professionals' => 'Profissionais',
            'clinical' => 'Clínico',
            'finance' => 'Financeiro',
            'stock' => 'Estoque',
            'sales' => 'Vendas',
            'whatsapp' => 'WhatsApp',
            'marketing' => 'Marketing',
            'service_orders' => 'Assistência técnica',
            'orders' => 'Pedidos',
            'settings' => 'Configurações',
            default => 'Outros',
        };
    }

    public function groupDescription(): string
    {
        return match ($this->groupKey()) {
            'scheduling' => CompanyModule::Scheduling->description(),
            'services' => 'Cadastro de serviços, preços e composição do catálogo.',
            'professionals' => 'Cadastro de profissionais, horários e pausas.',
            'clients' => 'Cadastro e gestão de clientes e pacientes da empresa.',
            'clinical' => CompanyModule::ClinicalRecords->description(),
            'finance' => CompanyModule::Finance->description(),
            'stock' => CompanyModule::Stock->description(),
            'sales' => CompanyModule::Sales->description(),
            'whatsapp' => CompanyModule::WhatsApp->description(),
            'marketing' => CompanyModule::Marketing->description(),
            'service_orders' => CompanyModule::ServiceOrders->description(),
            'orders' => CompanyModule::Orders->description(),
            'settings' => 'Painel inicial, perfil da empresa, integrações, assinatura e permissões da equipe.',

            default => '',
        };
    }

    public function shortLabel(): string
    {
        $label = self::options()[$this->value] ?? $this->value;
        $parts = explode(' · ', $label, 2);

        return $parts[1] ?? $label;
    }

    /**
     * @return list<array{key: string, label: string, description: string, options: array<string, string>}>
     */
    public static function groupedAvailableOptions(Company $company): array
    {
        $grouped = [];

        foreach (self::availableOptions($company) as $key => $label) {
            $permission = self::from($key);
            $group = $permission->groupKey();
            $grouped[$group] ??= [
                'key' => $group,
                'label' => $permission->groupLabel(),
                'description' => $permission->groupDescription(),
                'options' => [],
            ];
            $grouped[$group]['options'][$key] = $permission->shortLabel();
        }

        $order = ['scheduling', 'clients', 'services', 'professionals', 'clinical', 'finance', 'stock', 'sales', 'orders', 'service_orders', 'whatsapp', 'marketing', 'settings', 'other'];
        uksort($grouped, fn (string $left, string $right): int => ((array_search($left, $order, true) === false ? 99 : array_search($left, $order, true)) <=> (array_search($right, $order, true) === false ? 99 : array_search($right, $order, true))));

        return array_values($grouped);
    }

    /**
     * @param  list<string>  $permissions
     * @return array<string, list<string>>
     */
    public static function splitIntoGroups(Company $company, array $permissions): array
    {
        $groups = [];
        foreach (self::groupedAvailableOptions($company) as $group) {
            $groups[$group['key']] = array_values(array_intersect($permissions, array_keys($group['options'])));
        }

        return $groups;
    }

    /**
     * @param  array<string, list<string>|null>  $groups
     * @return list<string>
     */
    public static function flattenGroups(array $groups): array
    {
        $flat = [];
        foreach ($groups as $items) {
            if (is_array($items)) {
                $flat = [...$flat, ...array_values($items)];
            }
        }

        return array_values(array_unique($flat));
    }

    /**
     * @param  list<string>  $permissions
     */
    public static function summaryText(array $permissions, Company $company): string
    {
        $permissions = array_values(array_intersect($permissions, array_keys(self::availableOptions($company))));
        $count = count($permissions);
        if ($count === 0) {
            return 'Nenhuma permissão para os módulos ativos desta empresa.';
        }

        $parts = [];
        foreach (self::groupedAvailableOptions($company) as $group) {
            $quantity = count(array_intersect($permissions, array_keys($group['options'])));
            if ($quantity > 0) {
                $parts[] = $group['label'].' ('.$quantity.')';
            }
        }

        $prefix = $count === 1 ? '1 permissão' : $count.' permissões';

        return $prefix.': '.implode(', ', $parts).'.';
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return [
            self::ViewAppointments->value => 'Agenda · Visualizar agendamentos',
            self::CreateAppointments->value => 'Agenda · Cadastrar agendamentos',
            self::EditAppointments->value => 'Agenda · Editar, confirmar e reagendar',
            self::CancelAppointments->value => 'Agenda · Cancelar e registrar faltas',
            self::StartAppointments->value => 'Agenda · Iniciar atendimento',
            self::CompleteAppointments->value => 'Agenda · Finalizar atendimento',
            self::ManageScheduleBlocks->value => 'Agenda · Gerenciar bloqueios',
            self::ManageSchedulingSettings->value => 'Agenda · Alterar configurações',
            self::CreatePayables->value => 'Financeiro · Cadastrar contas a pagar',
            self::EditPayables->value => 'Financeiro · Editar contas a pagar',
            self::CancelPayables->value => 'Financeiro · Cancelar contas a pagar',
            self::RegisterFinancialPayments->value => 'Financeiro · Registrar pagamentos',
            self::ReverseFinancialPayments->value => 'Financeiro · Estornar pagamentos',
            self::ManageCash->value => 'Financeiro · Abrir, fechar e ajustar caixa',
            self::ManageFinancialSettings->value => 'Financeiro · Configurações, contas e transferências',
            self::ManageExpenseCategories->value => 'Financeiro · Gerenciar categorias',
            self::ViewFinancialReports->value => 'Financeiro · Visualizar relatórios',
            self::ExportFinancialReports->value => 'Financeiro · Exportar relatórios',
            self::ManageServiceOrders->value => 'Gerenciar ordens de serviço',
            self::ManagePatients->value => 'Gerenciar pacientes',
            self::ManageAppointments->value => 'Gerenciar agendamentos',
            self::ViewClinicalAlerts->value => 'Ver alertas clínicos',
            self::ViewClinicalRecords->value => 'Ver prontuários',
            self::WriteClinicalRecords->value => 'Criar registros clínicos',
            self::FinalizeClinicalRecords->value => 'Finalizar registros clínicos',
            self::AddClinicalAddenda->value => 'Adicionar adendos',
            self::ManageTreatmentPlans->value => 'Gerenciar planos de tratamento',
            self::ViewTreatmentPrices->value => 'Ver valores de tratamentos',
            self::ViewFinancial->value => 'Ver financeiro',
            self::ManagePermissions->value => 'Gerenciar permissões',
            self::ViewOrders->value => 'Ver pedidos',
            self::ManageOrders->value => 'Gerenciar pedidos',
            self::KitchenOrders->value => 'Cozinha / comanda',
            self::ViewClients->value => 'Clientes · Visualizar',
            self::CreateClients->value => 'Clientes · Cadastrar',
            self::EditClients->value => 'Clientes · Editar',
            self::DeactivateClients->value => 'Clientes · Inativar',
            self::ExportClients->value => 'Clientes · Exportar',
            self::ViewClientContacts->value => 'Clientes · Ver telefone e contato',
            self::ViewServices->value => 'Serviços · Visualizar',
            self::ManageServices->value => 'Serviços · Gerenciar',
            self::ViewServicePrices->value => 'Serviços · Ver valores',
            self::ViewProfessionals->value => 'Profissionais · Visualizar',
            self::ManageProfessionals->value => 'Profissionais · Gerenciar',
            self::ViewTattooRequests->value => 'Agenda · Ver solicitações de tatuagem',
            self::ManageTattooRequests->value => 'Agenda · Responder orçamentos de tatuagem',
            self::ViewTattooAiConversations->value => 'Agenda · Ver conversas da IA de tatuagem',
            self::ManageTattooAiConversations->value => 'Agenda · Assumir atendimento da IA de tatuagem',
            self::ManageClinicalSettings->value => 'Clínico · Alterar configurações',
            self::ViewProducts->value => 'Estoque · Visualizar produtos',
            self::ManageProducts->value => 'Estoque · Gerenciar produtos',
            self::ViewProductCosts->value => 'Estoque · Ver custo dos produtos',
            self::ManageSuppliers->value => 'Estoque · Gerenciar fornecedores',
            self::CreatePurchases->value => 'Estoque · Lançar compras',
            self::CancelPurchases->value => 'Estoque · Cancelar compras',
            self::ImportNfe->value => 'Estoque · Importar NF-e',
            self::CreateStockAdjustments->value => 'Estoque · Lançar ajustes',
            self::ViewStockMovements->value => 'Estoque · Ver movimentações',
            self::ViewInventory->value => 'Estoque · Ver posição de estoque',
            self::ViewSales->value => 'Vendas · Ver histórico',
            self::SellAtPos->value => 'Vendas · Abrir o PDV e vender',
            self::ApplySaleDiscount->value => 'Vendas · Aplicar desconto',
            self::CancelSales->value => 'Vendas · Cancelar venda',
            self::CancelOrders->value => 'Pedidos · Cancelar pedido',
            self::DeleteOrders->value => 'Pedidos · Excluir e restaurar pedidos',
            self::OperateFloor->value => 'Pedidos · Operar comandas',
            self::CloseFloorTabs->value => 'Pedidos · Fechar e cobrar comanda',
            self::ManageOnlineMenu->value => 'Pedidos · Gerenciar cardápio',
            self::ManageMenuCategories->value => 'Pedidos · Gerenciar categorias do cardápio',
            self::ManageDiningTables->value => 'Pedidos · Gerenciar mesas',
            self::ManageOrderSettings->value => 'Pedidos · Configurações de pedidos',
            self::ViewReceivables->value => 'Financeiro · Visualizar contas a receber',
            self::ManageReceivables->value => 'Financeiro · Gerenciar contas a receber',
            self::ManageFinancialAccounts->value => 'Financeiro · Gerenciar contas financeiras',
            self::ManageTransfers->value => 'Financeiro · Fazer transferências',
            self::ViewDre->value => 'Financeiro · Visualizar DRE',
            self::ViewCashFlow->value => 'Financeiro · Visualizar fluxo de caixa',
            self::ManageWhatsAppInstances->value => 'WhatsApp · Conectar e gerenciar instância',
            self::ViewWhatsAppConversations->value => 'WhatsApp · Ver conversas do bot',
            self::TakeOverWhatsAppConversations->value => 'WhatsApp · Assumir atendimento',
            self::ManageWhatsAppFlows->value => 'WhatsApp · Editar fluxos do bot',
            self::ManageCampaigns->value => 'Marketing · Criar e gerenciar campanhas',
            self::SendCampaigns->value => 'Marketing · Enviar campanhas',
            self::ManageWhatsAppContacts->value => 'Marketing · Gerenciar contatos',
            self::ImportWhatsAppContacts->value => 'Marketing · Importar contatos',
            self::ManageAutomations->value => 'Marketing · Editar automações',
            self::ViewLapsedClients->value => 'Marketing · Ver clientes sumidos',
            self::ViewServiceOrders->value => 'Assistência técnica · Visualizar ordens de serviço',
            self::ManageDeviceCompatibility->value => 'Assistência técnica · Gerenciar compatibilidade',
            self::ViewDashboard->value => 'Configurações · Ver o painel inicial',
            self::ManageCompanyProfile->value => 'Configurações · Editar perfil da empresa',
            self::ManageIntegrations->value => 'Configurações · Gerenciar integrações',
            self::ManageSubscription->value => 'Configurações · Gerenciar assinatura',
        ];
    }
}
