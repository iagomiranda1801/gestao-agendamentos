<?php

namespace Tests\Feature\Clients;

use App\Enums\AppointmentStatus;
use App\Enums\CompanyPermission;
use App\Enums\CompanyRole;
use App\Filament\App\Pages\Dashboard;
use App\Filament\App\Pages\NoShowClientsPage;
use App\Models\Appointment;
use App\Models\Client;
use App\Models\Professional;
use App\Models\Service;
use App\Services\Dashboard\OperationalDashboardAggregator;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\CreatesSchedulingFixtures;
use Tests\TestCase;

class NoShowClientsPageTest extends TestCase
{
    use CreatesSchedulingFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-15 15:00:00', 'UTC'));
    }

    private function appointment(array $setup, array $attributes = []): Appointment
    {
        return Appointment::factory()->forCompany($setup['company'])->noShow()->create(array_merge([
            'client_id' => $setup['client']->id,
            'professional_id' => $setup['professional']->id,
            'service_id' => $setup['service']->id,
            'created_by' => $setup['admin']->id,
            'start_at' => now()->subDays(2),
            'end_at' => now()->subDays(2)->addHour(),
            'client_name_snapshot' => $setup['client']->name,
            'client_phone_snapshot' => $setup['client']->phone,
        ], $attributes));
    }

    public function test_report_opens_and_only_lists_recorded_absences_from_current_tenant(): void
    {
        $setup = $this->createBookableSetup();
        $missing = $this->appointment($setup);
        $excluded = collect();
        foreach (AppointmentStatus::cases() as $status) {
            if ($status !== AppointmentStatus::NoShow) {
                $excluded->push($this->appointment($setup, ['status' => $status]));
            }
        }
        $excluded->push($this->appointment($setup, ['start_at' => now()->addDay()]));
        $other = $this->createBookableSetup();
        $excluded->push($this->appointment($other));
        $this->authenticateForAppTenant($setup['admin'], $setup['company']);

        $this->get(NoShowClientsPage::getUrl(['tenant' => $setup['company']]))
            ->assertOk()->assertSee('Clientes que não compareceram');
        Livewire::test(NoShowClientsPage::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$missing])
            ->assertCanNotSeeTableRecords($excluded);
    }

    public function test_summary_counts_clients_once_and_follows_search(): void
    {
        $setup = $this->createBookableSetup();
        $setup['client']->update(['name' => 'Ana Silva']);
        $this->appointment($setup);
        $this->appointment($setup);
        $otherClient = Client::factory()->forCompany($setup['company'])->create(['name' => 'Bia Souza']);
        $this->appointment($setup, ['client_id' => $otherClient->id, 'client_name_snapshot' => $otherClient->name]);
        $this->authenticateForAppTenant($setup['admin'], $setup['company']);

        $page = Livewire::test(NoShowClientsPage::class);
        $this->assertSame(['absences' => 3, 'clients' => 2], $page->instance()->summary());
        $page->searchTable('Ana Silva');
        $this->assertSame(['absences' => 2, 'clients' => 1], $page->instance()->summary());
    }

    public function test_period_uses_local_scheduled_date_including_end_of_day(): void
    {
        $setup = $this->createBookableSetup();
        $before = $this->appointment($setup, ['start_at' => '2026-12-02 02:59:59']);
        $start = $this->appointment($setup, ['start_at' => '2026-12-02 03:00:00']);
        $end = $this->appointment($setup, ['start_at' => '2026-12-03 02:59:59']);
        $after = $this->appointment($setup, ['start_at' => '2026-12-03 03:00:00']);
        $this->authenticateForAppTenant($setup['admin'], $setup['company']);

        Livewire::test(NoShowClientsPage::class)
            ->filterTable('period', ['from' => '2026-12-02', 'until' => '2026-12-02'])
            ->assertCanSeeTableRecords([$start, $end])
            ->assertCanNotSeeTableRecords([$before, $after])
            ->assertSee('02/12/2026 23:59');
    }

    public function test_service_and_professional_filters_are_applied(): void
    {
        $setup = $this->createBookableSetup();
        $wanted = $this->appointment($setup);
        $professional = Professional::factory()->forCompany($setup['company'])->create();
        $service = Service::factory()->forCompany($setup['company'])->create();
        $otherProfessional = $this->appointment($setup, ['professional_id' => $professional->id]);
        $otherService = $this->appointment($setup, ['service_id' => $service->id]);
        $this->authenticateForAppTenant($setup['admin'], $setup['company']);

        Livewire::test(NoShowClientsPage::class)
            ->filterTable('professional_id', $setup['professional']->id)
            ->filterTable('service_id', $setup['service']->id)
            ->assertCanSeeTableRecords([$wanted])
            ->assertCanNotSeeTableRecords([$otherProfessional, $otherService]);
    }

    public function test_csv_exports_all_filtered_rows_in_local_time(): void
    {
        $setup = $this->createBookableSetup();
        $setup['client']->update(['name' => 'Ana Exportacao']);
        for ($i = 0; $i < 12; $i++) {
            $this->appointment($setup, ['start_at' => '2026-12-03 02:30:00', 'service_name_snapshot' => 'Design; Henna']);
        }
        $otherClient = Client::factory()->forCompany($setup['company'])->create(['name' => 'Outra Pessoa']);
        $this->appointment($setup, ['client_id' => $otherClient->id, 'client_name_snapshot' => $otherClient->name]);
        $this->authenticateForAppTenant($setup['admin'], $setup['company']);
        $page = Livewire::test(NoShowClientsPage::class)->searchTable('Ana Exportacao');

        ob_start();
        try {
            ($page->instance()->exportCsv()->getCallback())();
            $csv = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $this->assertSame(12, substr_count($csv, 'Ana Exportacao'));
        $this->assertStringContainsString('02/12/2026 23:30', $csv);
        $this->assertStringContainsString('"Design; Henna"', $csv);
        $this->assertStringNotContainsString('Outra Pessoa', $csv);
    }

    public function test_own_agenda_scope_and_contact_visibility_are_respected(): void
    {
        $setup = $this->createBookableSetup();
        $employee = $this->createCompanyUser($setup['company'], role: CompanyRole::Employee);
        $setup['company']->users()->updateExistingPivot($employee->id, [
            'access_version' => CompanyPermission::ACCESS_VERSION,
            'permissions' => [CompanyPermission::ViewAppointments->value, CompanyPermission::ExportClients->value],
            'agenda_scope' => 'own',
        ]);
        $setup['professional']->update(['user_id' => $employee->id]);
        $own = $this->appointment($setup);
        $otherProfessional = Professional::factory()->forCompany($setup['company'])->create();
        $other = $this->appointment($setup, ['professional_id' => $otherProfessional->id]);
        $this->authenticateForAppTenant($employee, $setup['company']);

        $page = Livewire::test(NoShowClientsPage::class)
            ->assertCanSeeTableRecords([$own])
            ->assertCanNotSeeTableRecords([$other])
            ->assertTableColumnHidden('client_phone_snapshot');
        $this->assertSame(['absences' => 1, 'clients' => 1], $page->instance()->summary());

        ob_start();
        try {
            ($page->instance()->exportCsv()->getCallback())();
            $csv = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $this->assertStringNotContainsString('Telefone', $csv);
    }

    public function test_export_is_denied_without_export_permission(): void
    {
        $setup = $this->createBookableSetup();
        $setup['company']->users()->updateExistingPivot($setup['admin']->id, [
            'access_version' => CompanyPermission::ACCESS_VERSION,
            'permissions' => [CompanyPermission::ViewAppointments->value],
            'agenda_scope' => 'all',
        ]);
        $this->authenticateForAppTenant($setup['admin'], $setup['company']);

        Livewire::test(NoShowClientsPage::class)->assertActionHidden('export')
            ->call('exportCsv')->assertForbidden();
    }

    public function test_report_requires_scheduling_module_and_appointment_permission(): void
    {
        $setup = $this->createBookableSetup();
        $user = $this->createCompanyUser($setup['company'], role: CompanyRole::Accountant);
        $this->authenticateForAppTenant($user, $setup['company']);
        Livewire::test(NoShowClientsPage::class)->assertForbidden();

        $setup['company']->update(['enabled_modules' => ['stock']]);
        $this->authenticateForAppTenant($setup['admin'], $setup['company']);
        Livewire::test(NoShowClientsPage::class)->assertForbidden();
    }

    public function test_dashboard_shows_month_absences_and_links_to_report(): void
    {
        $setup = $this->createBookableSetup();
        $setup['client']->update(['name' => 'Ana Silva']);
        $first = $this->appointment($setup);
        $monthStart = $this->appointment($setup, ['start_at' => '2026-12-01 03:00:00']);
        $client = Client::factory()->forCompany($setup['company'])->create(['name' => 'Bia Souza']);
        $latest = $this->appointment($setup, ['client_id' => $client->id]);
        // Still November in the company's timezone.
        $this->appointment($setup, ['start_at' => '2026-12-01 02:59:59']);
        $this->appointment($setup, ['start_at' => now()->addDay()]);
        $this->appointment($setup, ['status' => AppointmentStatus::Cancelled]);
        $other = $this->createBookableSetup();
        $other['client']->update(['name' => 'Cliente de outra empresa']);
        $this->appointment($other);
        $this->authenticateForAppTenant($setup['admin'], $setup['company']);

        $dashboard = app(OperationalDashboardAggregator::class)->aggregate($setup['company']);
        $card = collect($dashboard['cards'])->firstWhere('label', 'Faltas no mês');
        $this->assertSame('3', $card['value']);
        $this->assertSame('2 cliente(s) não compareceram · Ver relatório', $card['description']);
        $this->assertSame(NoShowClientsPage::getUrl(), $card['url']);
        $this->assertSame([$latest->id, $first->id, $monthStart->id], $dashboard['noShows']['recent']->modelKeys());

        $this->get(Dashboard::getUrl(['tenant' => $setup['company']]))
            ->assertOk()->assertSee('Faltas no mês')
            ->assertSeeInOrder(['<h3 class="agendaqui-dashboard-panel__title">Clientes que não compareceram</h3>', 'Ver relatório de faltas', 'Bia Souza', 'Ana Silva'], escape: false)
            ->assertSee('13/12/2026 12:00')
            ->assertDontSee('Cliente de outra empresa')
            ->assertSee(NoShowClientsPage::getUrl(), escape: false);
    }

    public function test_dashboard_absences_follow_own_agenda_scope_and_permission(): void
    {
        $setup = $this->createBookableSetup();
        $own = $this->appointment($setup);
        $otherProfessional = Professional::factory()->forCompany($setup['company'])->create();
        $this->appointment($setup, ['professional_id' => $otherProfessional->id]);
        $employee = $this->createCompanyUser($setup['company'], role: CompanyRole::Employee);
        $setup['professional']->update(['user_id' => $employee->id]);
        $this->authenticateForAppTenant($employee, $setup['company']);

        $dashboard = app(OperationalDashboardAggregator::class)->aggregate($setup['company']);
        $this->assertSame('1', collect($dashboard['cards'])->firstWhere('label', 'Faltas no mês')['value']);
        $this->assertSame([$own->id], $dashboard['noShows']['recent']->modelKeys());

        $accountant = $this->createCompanyUser($setup['company'], role: CompanyRole::Accountant);
        $this->authenticateForAppTenant($accountant, $setup['company']);
        $dashboard = app(OperationalDashboardAggregator::class)->aggregate($setup['company']);
        $this->assertNull(collect($dashboard['cards'])->firstWhere('label', 'Faltas no mês'));
        $this->assertNull($dashboard['noShows']);
    }
}
