<?php

namespace Tests\Feature\Dashboard;

use App\Enums\CompanyModule;
use App\Enums\CompanyProfile;
use App\Enums\CompanyRole;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\PlatformInvoiceStatus;
use App\Filament\App\Pages\Dashboard;
use App\Filament\App\Pages\FloorServicePage;
use App\Filament\App\Pages\SubscriptionExpiredPage;
use App\Models\Order;
use App\Models\PlatformInvoice;
use App\Services\Company\CompanySubscriptionService;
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
            ->assertSee('Minhas faturas')
            ->assertDontSee('Ver fatura')
            ->assertSee('Agenda hoje')
            ->assertSee('Ações pendentes')
            ->assertSee('Últimas vendas');
    }

    public function test_dashboard_shows_only_the_tenants_invoice_and_keeps_history_after_payment(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00', 'UTC'));
        $company = $this->createCompany([
            'current_period_end' => now()->addDays(5),
            'quoted_price_cents' => 9900,
        ]);
        $invoice = PlatformInvoice::factory()->for($company)->create([
            'amount_cents' => 7890,
            'due_at' => CarbonImmutable::parse('2026-12-23 01:00:00', 'UTC'),
        ]);
        $other = PlatformInvoice::factory()->create();
        $this->authenticateForAppTenant($this->createCompanyUser($company), $company);
        $dashboard = Dashboard::getUrl(['tenant' => $company]);
        $subscription = SubscriptionExpiredPage::getUrl(['tenant' => $company]);

        $this->get($dashboard)->assertOk()
            ->assertSee('Minhas faturas')
            ->assertSee('href="'.$subscription.'#faturas"', false)
            ->assertSee($invoice->number)
            ->assertSee('Aberta')
            ->assertSee('R$ 78,90')
            ->assertSee('22/12/2026')
            ->assertSee('Ver fatura')
            ->assertSee('href="'.$subscription.'#pagamento"', false)
            ->assertDontSee('R$ 99,00')
            ->assertDontSee($other->number);

        $this->get($subscription)->assertOk()
            ->assertSee('id="pagamento"', false)
            ->assertSee('id="faturas"', false)
            ->assertSee($invoice->number)
            ->assertDontSee($other->number);

        app(CompanySubscriptionService::class)->payInvoice($invoice);
        $this->get($dashboard)->assertOk()
            ->assertSee('Minhas faturas')
            ->assertDontSee('Ver fatura')
            ->assertDontSee($invoice->number);
    }

    public function test_manager_sees_overdue_invoice_even_without_a_renewal_warning(): void
    {
        $company = $this->createCompany();
        $invoice = PlatformInvoice::factory()->for($company)->create([
            'status' => PlatformInvoiceStatus::Overdue,
            'due_at' => now()->subDay(),
        ]);
        $this->authenticateForAppTenant($this->createCompanyUser($company, role: CompanyRole::Manager), $company);

        $this->get(Dashboard::getUrl(['tenant' => $company]))->assertOk()
            ->assertSee($invoice->number)
            ->assertSee('Vencida')
            ->assertSee('Venceu em')
            ->assertSee('Ver fatura');

        app(CompanySubscriptionService::class)->cancelInvoice($invoice);
        $this->get(Dashboard::getUrl(['tenant' => $company]))->assertOk()
            ->assertSee('Minhas faturas')
            ->assertDontSee($invoice->number)
            ->assertDontSee('Ver fatura');
    }

    public function test_employee_cannot_see_the_invoice_or_billing_links_on_dashboard(): void
    {
        $company = $this->createCompany([
            'current_period_end' => now()->addDays(2),
            'quoted_price_cents' => 12345,
        ]);
        $invoice = PlatformInvoice::factory()->for($company)->create(['amount_cents' => 12345]);
        $this->authenticateForAppTenant($this->createCompanyUser($company, role: CompanyRole::Employee), $company);

        $this->get(Dashboard::getUrl(['tenant' => $company]))->assertOk()
            ->assertSee('Sua assinatura vence em')
            ->assertDontSee('Minhas faturas')
            ->assertDontSee('Ver fatura')
            ->assertDontSee('R$ 123,45')
            ->assertDontSee($invoice->number);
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
