<?php

namespace Tests\Feature\WhatsApp;

use App\Enums\WhatsAppAutomationSendStatus;
use App\Enums\WhatsAppAutomationType;
use App\Models\Client;
use App\Models\Company;
use App\Models\WhatsAppAutomationSend;
use App\Services\WhatsApp\Automations\WhatsAppAutomationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesSchedulingFixtures;
use Tests\TestCase;

class WhatsAppBirthdayAutomationTest extends TestCase
{
    use CreatesSchedulingFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.evolution.url' => 'https://evolution.test',
            'services.evolution.key' => 'test-key',
            'services.evolution.instance' => 'default',
        ]);

        Http::fake([
            'evolution.test/*' => Http::response(['key' => ['id' => 'ok'], 'status' => 'SENT'], 200),
        ]);

        // 10:00 in America/Sao_Paulo, after the default 09:00 send hour.
        Carbon::setTestNow(Carbon::parse('2026-09-01 13:00:00', 'UTC'));
    }

    public function test_disabled_birthday_automation_sends_nothing(): void
    {
        $setup = $this->createBirthdaySetup(birthDate: '1990-09-01');

        $this->enableBirthday($setup['company'], [
            'is_enabled' => false,
        ]);

        $queued = app(WhatsAppAutomationService::class)->processCompany($setup['company']);

        $this->assertSame(0, $queued);
        $this->assertDatabaseMissing('whatsapp_automation_sends', [
            'company_id' => $setup['company']->getKey(),
            'type' => WhatsAppAutomationType::Birthday->value,
        ]);
    }

    public function test_sends_only_to_todays_active_opted_in_clients_with_phone(): void
    {
        $setup = $this->createBirthdaySetup(birthDate: '1990-09-01');
        $company = $setup['company'];

        $otherDay = Client::factory()->forCompany($company)->active()->optedInForWhatsAppMarketing()->create([
            'name' => 'Outro dia',
            'phone' => '(11) 99999-0002',
            'birth_date' => '1990-09-02',
        ]);
        $inactive = Client::factory()->forCompany($company)->inactive()->optedInForWhatsAppMarketing()->create([
            'name' => 'Inativo',
            'phone' => '(11) 99999-0003',
            'birth_date' => '1988-09-01',
        ]);
        $noPhone = Client::factory()->forCompany($company)->active()->optedInForWhatsAppMarketing()->create([
            'name' => 'Sem telefone',
            'phone' => '',
            'birth_date' => '1985-09-01',
        ]);
        $otherCompany = $this->createSchedulingCompany();
        Client::factory()->forCompany($otherCompany)->active()->optedInForWhatsAppMarketing()->create([
            'name' => 'Outra empresa',
            'phone' => '(11) 99999-0004',
            'birth_date' => '1990-09-01',
        ]);

        $this->enableBirthday($company);

        $queued = app(WhatsAppAutomationService::class)->processCompany($company);

        $this->assertSame(1, $queued);
        $this->assertDatabaseHas('whatsapp_automation_sends', [
            'company_id' => $company->getKey(),
            'client_id' => $setup['client']->getKey(),
            'type' => WhatsAppAutomationType::Birthday->value,
            'status' => WhatsAppAutomationSendStatus::Sent->value,
            'birthday_year' => 2026,
        ]);
        $this->assertDatabaseMissing('whatsapp_automation_sends', ['client_id' => $otherDay->getKey()]);
        $this->assertDatabaseMissing('whatsapp_automation_sends', ['client_id' => $inactive->getKey()]);
        $this->assertDatabaseMissing('whatsapp_automation_sends', ['client_id' => $noPhone->getKey()]);
        $this->assertSame(0, app(WhatsAppAutomationService::class)->processCompany($otherCompany));
    }

    public function test_skips_client_without_marketing_consent(): void
    {
        $setup = $this->createBirthdaySetup(birthDate: '1990-09-01', marketingOptIn: false);
        $setup['client']->update(['whatsapp_confirmation_opt_in' => true]);

        $this->enableBirthday($setup['company']);

        $queued = app(WhatsAppAutomationService::class)->processCompany($setup['company']);

        $this->assertSame(0, $queued);
        $this->assertDatabaseMissing('whatsapp_automation_sends', [
            'client_id' => $setup['client']->getKey(),
            'type' => WhatsAppAutomationType::Birthday->value,
        ]);
    }

    public function test_does_not_send_twice_to_the_same_client_in_the_same_year(): void
    {
        $setup = $this->createBirthdaySetup(birthDate: '1990-09-01');
        $this->enableBirthday($setup['company']);

        $service = app(WhatsAppAutomationService::class);

        $this->assertSame(1, $service->processCompany($setup['company']));
        $this->assertSame(1, WhatsAppAutomationSend::query()->count());

        Carbon::setTestNow(Carbon::parse('2026-09-01 18:00:00', 'UTC'));
        $this->assertSame(0, $service->processCompany($setup['company']));
        $this->assertSame(1, WhatsAppAutomationSend::query()->count());

        Carbon::setTestNow(Carbon::parse('2027-09-01 13:00:00', 'UTC'));
        $this->assertSame(1, $service->processCompany($setup['company']));
        $this->assertSame(2, WhatsAppAutomationSend::query()->count());
        $this->assertDatabaseHas('whatsapp_automation_sends', [
            'client_id' => $setup['client']->getKey(),
            'birthday_year' => 2027,
            'status' => WhatsAppAutomationSendStatus::Sent->value,
        ]);
    }

    public function test_feb_29_birthday_is_sent_on_feb_28_in_non_leap_years(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-02-28 13:00:00', 'UTC'));

        $setup = $this->createBirthdaySetup(birthDate: '2000-02-29');
        $bornOnFeb28 = Client::factory()->forCompany($setup['company'])->active()->optedInForWhatsAppMarketing()->create([
            'name' => 'Nasceu em 28/02',
            'phone' => '(11) 99999-0028',
            'birth_date' => '1999-02-28',
        ]);

        $this->enableBirthday($setup['company']);

        $this->assertFalse(Carbon::parse('2027-02-28')->isLeapYear());
        $this->assertSame(2, app(WhatsAppAutomationService::class)->processCompany($setup['company']));
        $this->assertDatabaseHas('whatsapp_automation_sends', [
            'client_id' => $setup['client']->getKey(),
            'birthday_year' => 2027,
            'status' => WhatsAppAutomationSendStatus::Sent->value,
        ]);
        $this->assertDatabaseHas('whatsapp_automation_sends', [
            'client_id' => $bornOnFeb28->getKey(),
            'birthday_year' => 2027,
        ]);
    }

    public function test_feb_29_birthday_waits_for_feb_29_in_leap_years(): void
    {
        Carbon::setTestNow(Carbon::parse('2028-02-28 13:00:00', 'UTC'));

        $setup = $this->createBirthdaySetup(birthDate: '2000-02-29');
        $this->enableBirthday($setup['company']);

        $this->assertTrue(Carbon::parse('2028-02-28')->isLeapYear());
        $this->assertSame(0, app(WhatsAppAutomationService::class)->processCompany($setup['company']));

        Carbon::setTestNow(Carbon::parse('2028-02-29 13:00:00', 'UTC'));
        $this->assertSame(1, app(WhatsAppAutomationService::class)->processCompany($setup['company']));
        $this->assertDatabaseHas('whatsapp_automation_sends', [
            'client_id' => $setup['client']->getKey(),
            'birthday_year' => 2028,
            'status' => WhatsAppAutomationSendStatus::Sent->value,
        ]);
    }

    public function test_placeholders_and_optional_coupon_are_rendered(): void
    {
        $setup = $this->createBirthdaySetup(birthDate: '1990-09-01');
        $setup['client']->update(['name' => 'Maria Silva']);
        $setup['company']->update(['name' => 'Estúdio Lua']);

        $this->enableBirthday($setup['company'], [
            'message_template' => 'Feliz aniversário, {nome}! A equipe da {empresa} deseja um dia especial para você.',
            'coupon_text' => 'Use o cupom NIVER10 hoje.',
        ]);

        app(WhatsAppAutomationService::class)->processCompany($setup['company']);

        $send = WhatsAppAutomationSend::query()->sole();
        $this->assertStringContainsString('Feliz aniversário, Maria Silva!', $send->message_snapshot);
        $this->assertStringContainsString('A equipe da Estúdio Lua deseja um dia especial para você.', $send->message_snapshot);
        $this->assertStringContainsString('Use o cupom NIVER10 hoje.', $send->message_snapshot);

        WhatsAppAutomationSend::query()->delete();

        $this->enableBirthday($setup['company'], [
            'message_template' => 'Parabéns, {nome} da {empresa}! Cupom: {cupom}',
            'coupon_text' => 'NIVER10',
        ]);

        Carbon::setTestNow(Carbon::parse('2027-09-01 13:00:00', 'UTC'));
        app(WhatsAppAutomationService::class)->processCompany($setup['company']);

        $withPlaceholder = WhatsAppAutomationSend::query()->latest('id')->first();
        $this->assertSame('Parabéns, Maria Silva da Estúdio Lua! Cupom: NIVER10', $withPlaceholder?->message_snapshot);
    }

    public function test_does_not_send_before_configured_hour(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-01 11:30:00', 'UTC'));

        $setup = $this->createBirthdaySetup(birthDate: '1990-09-01');
        $this->enableBirthday($setup['company'], [
            'quiet_hours_start' => '09:00',
        ]);

        $this->assertSame(0, app(WhatsAppAutomationService::class)->processCompany($setup['company']));
        $this->assertDatabaseCount('whatsapp_automation_sends', 0);

        Carbon::setTestNow(Carbon::parse('2026-09-01 12:00:00', 'UTC'));
        $this->assertSame(1, app(WhatsAppAutomationService::class)->processCompany($setup['company']));
    }

    public function test_sends_on_sunday_birthday(): void
    {
        // 2026-09-06 is a Sunday; 13:00 UTC is 10:00 in America/Sao_Paulo.
        Carbon::setTestNow(Carbon::parse('2026-09-06 13:00:00', 'UTC'));

        $setup = $this->createBirthdaySetup(birthDate: '1991-09-06');
        $this->enableBirthday($setup['company']);

        $this->assertSame(1, app(WhatsAppAutomationService::class)->processCompany($setup['company']));
        $this->assertDatabaseHas('whatsapp_automation_sends', [
            'client_id' => $setup['client']->getKey(),
            'status' => WhatsAppAutomationSendStatus::Sent->value,
        ]);
    }

    /**
     * @return array{company: Company, client: Client}
     */
    protected function createBirthdaySetup(string $birthDate, bool $marketingOptIn = true): array
    {
        $setup = $this->createBookableSetup();
        $setup['client']->update([
            'phone' => '(11) 99999-0001',
            'birth_date' => $birthDate,
            'whatsapp_marketing_opt_in' => $marketingOptIn,
        ]);

        return $setup;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function enableBirthday(Company $company, array $data = []): void
    {
        $defaults = app(WhatsAppAutomationService::class)->getOrCreate($company, WhatsAppAutomationType::Birthday);

        app(WhatsAppAutomationService::class)->update($company, WhatsAppAutomationType::Birthday, [
            'is_enabled' => true,
            'message_template' => $defaults->message_template,
            'quiet_hours_start' => '09:00',
            ...$data,
        ]);
    }
}
