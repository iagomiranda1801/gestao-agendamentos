<?php

namespace App\Enums;

use App\Models\Company;
use App\Services\Company\CompanyModuleService;

enum CompanyPermission: string
{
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

        return [...$legacy, ...$granular];
    }

    public function module(): ?CompanyModule
    {
        if (str_starts_with($this->value, 'agenda.')) {
            return CompanyModule::Scheduling;
        }
        if (str_starts_with($this->value, 'financeiro.') || $this === self::ViewFinancial) {
            return CompanyModule::Finance;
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
            'clients' => 'Cadastro e gestão de clientes e pacientes da empresa.',
            'clinical' => CompanyModule::ClinicalRecords->description(),
            'finance' => CompanyModule::Finance->description(),
            'stock' => CompanyModule::Stock->description(),
            'sales' => CompanyModule::Sales->description(),
            'whatsapp' => CompanyModule::WhatsApp->description(),
            'marketing' => CompanyModule::Marketing->description(),
            'service_orders' => CompanyModule::ServiceOrders->description(),
            'orders' => CompanyModule::Orders->description(),
            'settings' => 'Gestão de usuários, papéis e permissões da própria empresa.',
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

        $order = ['scheduling', 'clients', 'clinical', 'finance', 'stock', 'sales', 'whatsapp', 'marketing', 'service_orders', 'orders', 'settings', 'other'];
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
        ];
    }
}
