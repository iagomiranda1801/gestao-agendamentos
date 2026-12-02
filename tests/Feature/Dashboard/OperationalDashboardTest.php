<?php

namespace Tests\Feature\Dashboard;

use App\Enums\CompanyModule;
use App\Enums\CompanyProfile;
use App\Enums\CompanyRole;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Filament\App\Pages\Dashboard;
use App\Filament\App\Pages\FloorServicePage;
use App\Models\Order;
use App\Services\Dashboard\OperationalDashboardAggregator;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class OperationalDashboardTest extends TestCase
{
    public function test_company_user_can_see_operational_dashboard(): void
    {
        $company = $this->createCompany();
        $user = $this->createCompanyUser($company);

        $this->authenticateForAppTenant($user, $company);

        $this->get(Dashboard::getUrl(['tenant' => $company]))
            ->assertOk()
            ->assertSee('Agenda hoje')
            ->assertSee('Ações pendentes')
            ->assertSee('Últimas vendas');
    }

    public function test_alert_counts_only_this_companys_open_floor_tabs_older_than_two_hours(): void
    {
        $now = CarbonImmutable::parse('2026-12-02 12:00:00', 'UTC');
        $this->travelTo($now);

        $company = $this->createCompany([
            'business_profile' => CompanyProfile::Restaurant,
            'enabled_modules' => [CompanyModule::Orders->value],
        ]);
        $user = $this->createCompanyUser($company);

        $tabs = Order::factory()->forCompany($company)->dineIn()->state(['channel' => OrderChannel::Floor]);
        $old = $now->subHours(2)->subSecond();
        $late = $tabs->create(['received_at' => $old, 'status' => OrderStatus::Ready]);
        $legacy = $tabs->create(['received_at' => null, 'created_at' => $old]);
        $tabs->create(['received_at' => $now->subHours(2)]);
        $tabs->create(['received_at' => $now->subHour(), 'created_at' => $old]);
        $tabs->create(['received_at' => $old, 'status' => OrderStatus::Completed]);
        $tabs->create(['received_at' => $old, 'status' => OrderStatus::Cancelled]);
        $tabs->create(['received_at' => $old, 'channel' => OrderChannel::Online]);
        $tabs->forCompany($this->createCompany())->create(['received_at' => $old]);

        $this->authenticateForAppTenant($user, $company);

        $label = 'Comandas abertas há mais de 2 horas';
        $url = FloorServicePage::getUrl();
        $alerts = app(OperationalDashboardAggregator::class)->aggregate($company)['alerts'];
        $alert = collect($alerts)->firstWhere('label', $label);
        $this->assertSame(2, $alert['count']);
        $this->assertSame($url, $alert['url']);

        $dashboardUrl = Dashboard::getUrl(['tenant' => $company]);
        $this->get($dashboardUrl)
            ->assertOk()
            ->assertSee('Ações pendentes')
            ->assertSee($label)
            ->assertSee('href="'.$url.'"', false);

        $late->update(['status' => OrderStatus::Completed]);
        $legacy->update(['status' => OrderStatus::Cancelled]);
        $this->get($dashboardUrl)->assertOk()->assertDontSee($label);
    }

    public function test_floor_alert_is_hidden_when_user_cannot_operate_floor_tabs(): void
    {
        $company = $this->createCompany([
            'business_profile' => CompanyProfile::Restaurant,
            'enabled_modules' => [CompanyModule::Orders->value],
        ]);
        $user = $this->createCompanyUser($company, role: CompanyRole::Accountant);
        $this->authenticateForAppTenant($user, $company);

        Order::factory()->forCompany($company)->dineIn()->create([
            'channel' => OrderChannel::Floor,
            'received_at' => now()->subHours(3),
        ]);

        $this->get(Dashboard::getUrl(['tenant' => $company]))
            ->assertOk()
            ->assertDontSee('Comandas abertas há mais de 2 horas');
    }
}
