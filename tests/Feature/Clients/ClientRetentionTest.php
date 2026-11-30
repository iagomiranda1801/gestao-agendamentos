<?php

namespace Tests\Feature\Clients;

use App\Enums\ClientRetentionBand;
use App\Enums\CompanyRole;
use App\Enums\WhatsAppAutomationSendStatus;
use App\Enums\WhatsAppAutomationType;
use App\Filament\App\Pages\Dashboard;
use App\Filament\App\Pages\LapsedClientsPage;
use App\Filament\App\Resources\Clients\Pages\ListClients;
use App\Models\Appointment;
use App\Models\Attendance;
use App\Models\Client;
use App\Models\WhatsAppAutomationSend;
use App\Services\Clients\ClientRetentionService;
use App\Services\WhatsApp\Automations\WhatsAppAutomationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\Concerns\CreatesSchedulingFixtures;
use Tests\TestCase;

class ClientRetentionTest extends TestCase
{
    use CreatesSchedulingFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-09-01 13:00:00', 'UTC'));
    }

    /**
     * @param  array<string, mixed>  $setup
     * @param  list<int>  $daysAgo
     */
    protected function visits(array $setup, Client $client, array $daysAgo, float $amount = 100, string $service = 'Henna'): void
    {
        foreach ($daysAgo as $days) {
            $appointment = Appointment::factory()->forCompany($setup['company'])->completed()->create([
                'client_id' => $client->getKey(),
                'professional_id' => $setup['professional']->getKey(),
                'service_id' => $setup['service']->getKey(),
                'start_at' => now()->subDays($days)->subHour(),
                'end_at' => now()->subDays($days),
                'client_name_snapshot' => $client->name,
                'service_name_snapshot' => $service,
                'created_by' => $setup['admin']->getKey(),
            ]);

            Attendance::factory()->forAppointment($appointment)->create([
                'service_name_snapshot' => $service,
                'final_amount' => $amount,
                'completed_by' => null,
                'completed_at' => now()->subDays($days),
            ]);
        }
    }

    protected function service(): ClientRetentionService
    {
        return app(ClientRetentionService::class);
    }

    public function test_retention_survives_database_cache_with_class_deserialization_disabled(): void
    {
        config(['cache.default' => 'database', 'cache.serializable_classes' => false]);
        $setup = $this->createBookableSetup();
        $company = $setup['company'];
        $this->visits($setup, $setup['client'], [105, 75, 45]);

        $fresh = $this->service()->lapsed($company);
        $cached = $this->service()->lapsed($company);

        $this->assertCount(1, $cached);
        $this->assertEquals($fresh->all(), $cached->all());
        $this->assertSame(1, $this->service()->summary($company)['bands']['late']);
        $this->assertSame([$setup['client']->getKey()], $this->service()->lapsedClientIds($company));

        $this->service()->setMinDays($company, 60);
        $this->assertEmpty($this->service()->lapsed($company));
    }

    public function test_lapsed_page_ignores_legacy_object_cache_and_opens_with_warm_database_cache(): void
    {
        config(['cache.default' => 'database', 'cache.serializable_classes' => false]);
        $setup = $this->createBookableSetup();
        $company = $setup['company'];
        $this->visits($setup, $setup['client'], [50]);
        Cache::put('client-retention:'.$company->getKey(), $this->service()->lapsed($company)->all(), 300);
        $this->service()->forget($company);
        $this->assertInstanceOf(\__PHP_Incomplete_Class::class, Cache::get('client-retention:'.$company->getKey())[0]);
        $this->authenticateForAppTenant($setup['admin'], $company);

        $url = LapsedClientsPage::getUrl(['tenant' => $company]);
        $this->get($url)->assertOk();
        $this->get($url)->assertOk()->assertSee($setup['client']->name);
        $this->get(Dashboard::getUrl(['tenant' => $company]))->assertOk();
    }

    public function test_rhythm_is_average_interval_between_visits(): void
    {
        $setup = $this->createBookableSetup();
        // visitas a cada 30 dias; última há 45 dias -> atrasado
        $this->visits($setup, $setup['client'], [105, 75, 45]);

        $row = $this->service()->row($setup['company'], $setup['client']->getKey());

        $this->assertNotNull($row);
        $this->assertSame(30, $row->rhythmDays);
        $this->assertSame(45, $row->daysSince);
        $this->assertSame(3, $row->visits);
        $this->assertSame(ClientRetentionBand::Late, $row->band);
        $this->assertSame('Henna', $row->lastService);
        $this->assertEqualsWithDelta(100.0, $row->monthlyValue, 0.01);
    }

    public function test_rhythm_respects_minimum_of_twenty_days(): void
    {
        $setup = $this->createBookableSetup();
        // vem toda semana; há 15 dias sem vir -> ainda não é sumido (mínimo 20)
        $this->visits($setup, $setup['client'], [36, 29, 22, 15]);

        $this->assertNull($this->service()->row($setup['company'], $setup['client']->getKey()));

        Carbon::setTestNow(now()->addDays(7));
        $this->service()->forget($setup['company']);

        $row = $this->service()->row($setup['company'], $setup['client']->getKey());
        $this->assertNotNull($row);
        $this->assertSame(20, $row->rhythmDays);
        $this->assertSame(ClientRetentionBand::Late, $row->band);
    }

    public function test_single_visit_uses_minimum_rhythm(): void
    {
        $setup = $this->createBookableSetup();
        $this->visits($setup, $setup['client'], [25]);

        $row = $this->service()->row($setup['company'], $setup['client']->getKey());

        $this->assertSame(20, $row?->rhythmDays);
    }

    public function test_minimum_days_is_configurable_per_company(): void
    {
        $setup = $this->createBookableSetup();
        $this->visits($setup, $setup['client'], [25]);

        $this->service()->setMinDays($setup['company'], 30);

        $this->assertSame(30, $this->service()->minDays($setup['company']));
        $this->assertNull($this->service()->row($setup['company'], $setup['client']->getKey()));
    }

    public function test_bands(): void
    {
        $this->assertNull(ClientRetentionService::bandFor(20, 20));
        $this->assertSame(ClientRetentionBand::Late, ClientRetentionService::bandFor(21, 20));
        $this->assertSame(ClientRetentionBand::AtRisk, ClientRetentionService::bandFor(40, 20));
        $this->assertSame(ClientRetentionBand::Lost, ClientRetentionService::bandFor(91, 60));
        $this->assertSame(ClientRetentionBand::Late, ClientRetentionService::bandFor(70, 60));
    }

    public function test_excludes_clients_with_future_appointment_and_inactive_clients(): void
    {
        $setup = $this->createBookableSetup();
        $company = $setup['company'];

        $booked = $setup['client'];
        $this->visits($setup, $booked, [60]);
        Appointment::factory()->forCompany($company)->confirmed()->create([
            'client_id' => $booked->getKey(),
            'professional_id' => $setup['professional']->getKey(),
            'service_id' => $setup['service']->getKey(),
            'start_at' => now()->addDays(3),
            'end_at' => now()->addDays(3)->addHour(),
            'client_name_snapshot' => $booked->name,
            'created_by' => $setup['admin']->getKey(),
        ]);

        $inactive = Client::factory()->forCompany($company)->create(['is_active' => false]);
        $this->visits($setup, $inactive, [60]);

        $lapsed = Client::factory()->forCompany($company)->active()->create();
        $this->visits($setup, $lapsed, [60]);

        $this->assertSame([$lapsed->getKey()], $this->service()->lapsedClientIds($company));
    }

    public function test_is_tenant_isolated(): void
    {
        $a = $this->createBookableSetup();
        $b = $this->createBookableSetup($this->createSchedulingCompany());

        $this->visits($a, $a['client'], [50]);
        $this->visits($b, $b['client'], [50]);

        $this->assertSame([$a['client']->getKey()], $this->service()->lapsedClientIds($a['company']));
        $this->assertSame([$b['client']->getKey()], $this->service()->lapsedClientIds($b['company']));
    }

    public function test_summary_counts_returns_after_win_back(): void
    {
        $setup = $this->createBookableSetup();
        $company = $setup['company'];
        $automation = app(WhatsAppAutomationService::class)->getOrCreate($company, WhatsAppAutomationType::WinBack);

        $send = new WhatsAppAutomationSend([
            'client_id' => $setup['client']->getKey(),
            'type' => WhatsAppAutomationType::WinBack,
            'phone' => '5511999990000',
            'message_snapshot' => 'Oi',
            'status' => WhatsAppAutomationSendStatus::Sent,
            'sent_at' => now()->subDays(10),
        ]);
        $send->company_id = $company->getKey();
        $send->whatsapp_automation_id = $automation->getKey();
        $send->save();

        $this->visits($setup, $setup['client'], [40, 2]);

        $summary = $this->service()->summary($company);

        $this->assertSame(1, $summary['win_back_sent']);
        $this->assertSame(1, $summary['win_back_returned']);
    }

    public function test_dashboard_shows_retention_widget(): void
    {
        $setup = $this->createBookableSetup();
        $this->visits($setup, $setup['client'], [50]);

        $this->authenticateForAppTenant($setup['admin'], $setup['company']);

        $this->get(Dashboard::getUrl(['tenant' => $setup['company']]))
            ->assertOk()
            ->assertSee('Clientes pra reconquistar')
            ->assertSee('Em risco');
    }

    public function test_admin_can_open_lapsed_list(): void
    {
        $setup = $this->createBookableSetup();
        $this->visits($setup, $setup['client'], [50]);
        $other = Client::factory()->forCompany($setup['company'])->active()->create();
        $this->visits($setup, $other, [5]);

        $this->authenticateForAppTenant($setup['admin'], $setup['company']);

        $this->get(LapsedClientsPage::getUrl(['tenant' => $setup['company']]))
            ->assertOk()
            ->assertSee('Clientes pra reconquistar');

        Livewire::test(LapsedClientsPage::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$setup['client']])
            ->assertCanNotSeeTableRecords([$other])
            ->assertSee('Em risco');
    }

    public function test_lapsed_list_filters_by_band(): void
    {
        $setup = $this->createBookableSetup();
        $late = $setup['client'];
        $this->visits($setup, $late, [25]);
        $lost = Client::factory()->forCompany($setup['company'])->active()->create();
        $this->visits($setup, $lost, [120]);

        $this->authenticateForAppTenant($setup['admin'], $setup['company']);

        Livewire::test(LapsedClientsPage::class)
            ->filterTable('band', ClientRetentionBand::Lost->value)
            ->assertCanSeeTableRecords([$lost])
            ->assertCanNotSeeTableRecords([$late]);
    }

    public function test_admin_can_open_empty_lapsed_list(): void
    {
        $setup = $this->createBookableSetup();
        $this->authenticateForAppTenant($setup['admin'], $setup['company']);

        $this->get(LapsedClientsPage::getUrl(['tenant' => $setup['company']]))
            ->assertOk()
            ->assertSee('Nenhum cliente sumido');
    }

    public function test_lapsed_list_uses_band_from_url(): void
    {
        $setup = $this->createBookableSetup();
        $this->visits($setup, $setup['client'], [25]);
        $lost = Client::factory()->forCompany($setup['company'])->active()->create();
        $this->visits($setup, $lost, [120]);
        $this->authenticateForAppTenant($setup['admin'], $setup['company']);

        $this->get(LapsedClientsPage::getUrl([
            'tenant' => $setup['company'],
            'faixa' => ClientRetentionBand::Lost->value,
        ]))->assertOk();

        Livewire::withQueryParams(['faixa' => ClientRetentionBand::Lost->value])
            ->test(LapsedClientsPage::class)
            ->assertCanSeeTableRecords([$lost])
            ->assertCanNotSeeTableRecords([$setup['client']]);
    }

    public function test_employee_cannot_open_lapsed_list(): void
    {
        $setup = $this->createBookableSetup();
        $employee = $this->createCompanyUser($setup['company'], role: CompanyRole::Employee);

        $this->authenticateForAppTenant($employee, $setup['company']);

        Livewire::test(LapsedClientsPage::class)->assertForbidden();
    }

    public function test_clients_table_has_lapsed_filter(): void
    {
        $setup = $this->createBookableSetup();
        $this->visits($setup, $setup['client'], [50]);
        $recent = Client::factory()->forCompany($setup['company'])->active()->create();
        $this->visits($setup, $recent, [3]);

        $this->authenticateForAppTenant($setup['admin'], $setup['company']);

        Livewire::test(ListClients::class)
            ->filterTable('lapsed', true)
            ->assertCanSeeTableRecords([$setup['client']])
            ->assertCanNotSeeTableRecords([$recent]);
    }

    public function test_suggested_message_mentions_last_service(): void
    {
        $setup = $this->createBookableSetup();
        $setup['client']->update(['name' => 'Ana Souza', 'phone' => '(11) 99999-0001']);
        $this->visits($setup, $setup['client'], [35]);

        $row = $this->service()->row($setup['company'], $setup['client']->getKey());
        $message = $this->service()->suggestedMessage($row, $setup['company']);

        $this->assertStringContainsString('Oi Ana, já faz 35 dias da sua henna', $message);
        $this->assertStringStartsWith('https://wa.me/55', (string) $this->service()->whatsappUrl($row, $setup['company']));
    }
}
