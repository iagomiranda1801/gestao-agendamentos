<?php

namespace Tests\Feature\AI;

use App\Enums\CompanyModule;
use App\Filament\Admin\Pages\AIUsagePage;
use App\Filament\Admin\Resources\Companies\Pages\EditCompany;
use App\Filament\App\Pages\OperationsAssistantPage;
use App\Filament\App\Pages\RegisterExpensePage;
use App\Models\Company;
use App\Models\ExpenseCategory;
use App\Services\AI\CompanyAudioService;
use App\Services\WhatsApp\Audio\AudioTranscription;
use App\Services\WhatsApp\Audio\WhatsAppAudioService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

class CompanyAudioTest extends TestCase
{
    private const MODULES = ['ai_assistant', 'whatsapp', 'finance', 'audio_transcription'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        config([
            'services.openrouter.api_key' => 'platform-fixture',
            'services.openrouter.base_url' => 'https://router.test/api/v1',
            'services.whatsapp_audio.enabled' => true,
            'services.whatsapp_audio.max_seconds' => 180,
        ]);
    }

    private function company(array $attributes = []): Company
    {
        return $this->createCompany($attributes + ['enabled_modules' => self::MODULES, 'audio_key_source' => 'platform'])->refresh();
    }

    private function fakeAudio(): void
    {
        Http::fake(['router.test/*' => Http::response([
            'choices' => [['message' => ['content' => 'Registrar despesa de energia']]],
            'usage' => ['cost' => 0.00002345, 'prompt_tokens' => 12, 'completion_tokens' => 5],
        ])]);
    }

    public function test_admin_controls_channels_model_encrypted_key_and_grant(): void
    {
        $this->assertNotContains(CompanyModule::AudioTranscription, CompanyModule::billingPreset('complete'));
        $this->assertArrayNotHasKey('audio_transcription', CompanyModule::options(false));
        $company = $this->createCompany();
        $this->actingAs($this->createSuperAdmin());
        Http::fake(['router.test/*' => Http::response(['data' => [
            ['id' => 'model/voice', 'architecture' => ['input_modalities' => ['audio'], 'output_modalities' => ['text']]],
            ['id' => 'model/text-only', 'architecture' => ['input_modalities' => ['text'], 'output_modalities' => ['text']]],
        ]])]);
        $page = Livewire::test(EditCompany::class, ['record' => $company->id])
            ->assertFormFieldHidden('audio_model')
            ->fillForm(['enabled_modules' => self::MODULES])
            ->assertFormFieldVisible('audio_model')
            ->assertFormFieldExists('audio_model', fn ($field) => isset($field->getOptions()['model/voice']) && ! isset($field->getOptions()['model/text-only']))
            ->fillForm(['audio_model' => 'model/voice', 'audio_api_key' => 'secret-voice',
                'audio_key_source' => 'company', 'audio_monthly_minutes' => 100, 'audio_max_seconds' => 45,
                'audio_assistant' => false, 'audio_whatsapp' => true])
            ->call('save')->assertHasNoErrors()->assertSet('data.audio_api_key', null);
        $company->refresh();
        $this->assertSame('secret-voice', $company->audio_api_key);
        $this->assertNotSame('secret-voice', $company->getRawOriginal('audio_api_key'));
        $this->assertArrayNotHasKey('audio_api_key', $company->toArray());
        $this->assertSame(100, $company->audio_monthly_minutes);
        $this->assertSame(45, $company->audio_max_seconds);
        $this->assertFalse($company->audio_assistant);
        $this->assertSame('model/voice', $company->audio_model);
        Livewire::test(EditCompany::class, ['record' => $company->id])->assertDontSee('secret-voice')
            ->fillForm(['audio_key_source' => 'platform'])->call('save')->assertHasNoErrors();
        $this->assertSame('platform', $company->refresh()->audio_key_source);
        $page = Livewire::test(EditCompany::class, ['record' => $company->id])
            ->fillForm(['enabled_modules' => ['whatsapp']])->call('save')->assertHasNoErrors();
        $this->assertSame('company', $company->refresh()->audio_key_source);
        $this->assertFalse(app(CompanyAudioService::class)->enabled($company, 'whatsapp'));
    }

    public function test_company_admin_cannot_release_audio_or_select_platform_and_disabled_alerts_are_respected(): void
    {
        $company = $this->company(['audio_monthly_minutes' => 1, 'audio_alerts' => false]);
        $admin = $this->createCompanyUser($company);
        $this->actingAs($admin);
        Livewire::test(EditCompany::class, ['record' => $company->id])->assertForbidden();
        $this->fakeAudio();
        $service = app(CompanyAudioService::class);
        $this->assertTrue($service->transcribe($company, 'whatsapp', 'full', 'audio', 'ogg', 60)->isOk());
        $this->assertSame(0, $admin->notifications()->count());
        $this->assertSame(AudioTranscription::LIMIT, $service->transcribe($company, 'assistant', 'extra', 'a', 'wav', 1)->status);
        Http::assertSentCount(1);
    }

    public function test_no_implicit_platform_key_and_revoked_queued_audio_never_downloads(): void
    {
        $company = $this->company(['audio_key_source' => 'company']);
        $wa = app(WhatsAppAudioService::class);
        $this->assertSame(AudioTranscription::UNAVAILABLE, $wa->transcribe($company, 'inst', '1', 3)->status);
        Company::whereKey($company->id)->update(['audio_key_source' => 'platform', 'audio_whatsapp' => false]);
        $this->assertSame(AudioTranscription::DISABLED, $wa->transcribe($company, 'inst', '2', 3)->status);
        $company->refresh()->update(['enabled_modules' => ['whatsapp'], 'audio_whatsapp' => true]);
        $this->assertSame(AudioTranscription::DISABLED, $wa->transcribe($company, 'inst', '3', 3)->status);
        $this->assertDatabaseEmpty('audio_usages');
        Http::assertNothingSent();
    }

    public function test_shared_seconds_renew_locally_and_alert_once_on_crossing_each_threshold(): void
    {
        $this->travelTo('2026-12-31 23:56:00 America/Sao_Paulo');
        $this->fakeAudio();
        $company = $this->company(['audio_monthly_minutes' => 1, 'audio_max_seconds' => 50]);
        $user = $this->createCompanyUser($company);
        $admin = $this->createSuperAdmin();
        $service = app(CompanyAudioService::class);
        $run = fn (string $id, int $seconds, string $channel = 'whatsapp') => $service->transcribe($company, $channel, $id, 'audio', 'ogg', $seconds);
        $this->assertSame(AudioTranscription::TOO_LONG, $run('long', 51)->status);
        $this->assertTrue($run('one', 48)->isOk());
        $this->assertSame(AudioTranscription::DUPLICATE, $run('one', 48)->status);
        $this->assertSame(AudioTranscription::LIMIT, $run('large', 13, 'assistant')->status);
        $this->assertTrue($run('two', 12, 'assistant')->isOk());
        $this->assertSame(AudioTranscription::LIMIT, $run('three', 1)->status);
        $this->assertSame(2, $admin->notifications()->count());
        $this->assertSame(2, $user->notifications()->count());
        $this->travel(5)->minutes();
        $this->assertTrue($run('four', 9)->isOk());
        $other = $this->company();
        $this->assertTrue($service->transcribe($other, 'whatsapp', 'one', 'audio', 'ogg', 48)->isOk());
        Http::assertSentCount(4);
        $this->assertDatabaseHas('audio_usages', ['local_date' => '2027-01-01', 'seconds' => 9]);
        $this->assertDatabaseHas('audio_usages', ['input_tokens' => 12, 'output_tokens' => 5, 'cost_usd' => 0.00002345]);
    }

    public function test_failures_release_capacity_and_company_key_is_never_replaced_on_error(): void
    {
        $company = $this->company(['audio_monthly_minutes' => 1, 'audio_key_source' => 'company', 'audio_api_key' => 'exclusive-key', 'audio_model' => 'voice/model']);
        Http::fake(['router.test/*' => Http::sequence()->push([], 402)->push([
            'choices' => [['message' => ['content' => '[inaudível]']]], 'usage' => ['cost' => 0.01],
        ])->push(['choices' => [['message' => ['content' => 'Oi']]]])]);
        $service = app(CompanyAudioService::class);
        foreach (['failed', 'inaudible', 'ok'] as $id) {
            $result = $service->transcribe($company, 'whatsapp', $id, 'audio', 'ogg', 60);
            $this->assertSame($id === 'ok', $result->isOk());
            $this->assertDatabaseHas('audio_usages', ['status' => $id]);
        }
        Http::assertSentCount(3);
        Http::assertNotSent(fn (Request $r) => $r->header('Authorization')[0] !== 'Bearer exclusive-key' || $r['model'] !== 'voice/model');
        $this->assertDatabaseHas('audio_usages', ['status' => 'inaudible', 'cost_usd' => 0.01]);
        $this->assertDatabaseHas('audio_usages', ['status' => 'ok', 'cost_usd' => null]);
    }

    public function test_report_is_admin_only_and_filters_cost_by_company_month_model_and_channel(): void
    {
        $this->fakeAudio();
        $company = $this->company(['audio_model' => 'voice/model']);
        $other = $this->company();
        $service = app(CompanyAudioService::class);
        $service->transcribe($company, 'whatsapp', 'test', 'a', 'wav', 42);
        $service->transcribe($other, 'assistant', 'test', 'b', 'wav', 8);
        $this->actingAs($this->createCompanyUser($company));
        Livewire::test(AIUsagePage::class)->assertForbidden();
        $this->actingAs($this->createSuperAdmin());
        Livewire::test(AIUsagePage::class)->assertSee($company->name)->assertSee('US$ 0,000047')
            ->set('company', (string) $company->id)->assertDontSee('/admin/companies/'.$other->id.'/edit', false)
            ->set('model', 'voice/model')->assertSee('US$ 0,000023')
            ->set('channel', 'assistant')->assertSee('US$ 0,000000')
            ->call('resetFilters')->set('month', '2020-01')->assertSee('US$ 0,000000');
    }

    private function voice(Company $company, string $id, string $binary): TestResponse
    {
        return $this->call('POST', route('filament.app.assistant.audio', ['tenant' => $company]), [], [], [], [
            'CONTENT_TYPE' => 'audio/wav', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_RECORDING_ID' => $id,
        ], $binary);
    }

    public function test_microphone_uses_actual_samples_and_requires_access_even_on_direct_post(): void
    {
        $this->fakeAudio();
        $company = $this->company(['audio_max_seconds' => 2]);
        $this->authenticateForAppTenant($this->createCompanyUser($company), $company);
        $id = (string) Str::uuid();
        $pcm = str_repeat("\0", 32002);
        $wav = 'RIFF'.pack('V', 36 + strlen($pcm)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16).'data'.pack('V', strlen($pcm)).$pcm;
        Livewire::test(OperationsAssistantPage::class)->assertSee('Gravar comando de voz');
        $this->voice($company, $id, 'invalid')->assertStatus(422);
        $this->voice($company, $id, $wav)->assertOk()->assertJson(['text' => 'Registrar despesa de energia']);
        $this->voice($company, $id, $wav)->assertStatus(422);
        $this->assertDatabaseHas('audio_usages', ['company_id' => $company->id, 'seconds' => 2, 'channel' => 'assistant']);
        $company->update(['audio_assistant' => false]);
        $this->voice($company, (string) Str::uuid(), $wav)->assertForbidden();
        Http::assertSentCount(1);
        $this->assertDatabaseEmpty('payables');
    }

    public function test_expense_draft_uses_only_authorized_company_fields_and_requires_review(): void
    {
        $company = $this->company();
        $this->authenticateForAppTenant($this->createCompanyUser($company), $company);
        $company->schedulingSetting()->create(['ai_provider' => 'openrouter', 'ai_model' => 'chat', 'ai_api_key' => 'chat-company']);
        $category = ExpenseCategory::factory()->forCompany($company)->create(['name' => 'Energia']);
        Http::fake(['openrouter.ai/*' => Http::response(['choices' => [['message' => ['content' => json_encode([
            'action' => 'expense', 'data' => ['description' => 'Conta de luz', 'total_amount' => '150.00', 'category' => 'Energia', 'paid_now' => true,
                'financial_account_id' => 999, 'expense_category_id' => 999, 'due_date' => '2026-12-25'],
        ])]]]])]);
        Livewire::test(OperationsAssistantPage::class)->assertSee('Registrar despesa')
            ->set('requestText', 'Registrar despesa de energia de 150 reais')->call('prepare')->assertHasNoErrors()->assertRedirect();
        $token = array_key_last(session('assistant_drafts'));
        Livewire::withQueryParams(['assistant' => $token])->test(RegisterExpensePage::class)
            ->assertFormSet(['description' => 'Conta de luz', 'expense_category_id' => $category->id,
                'total_amount' => '150.00', 'paid_now' => false, 'due_date' => '2026-12-25'])
            ->assertSee('Confira o vencimento');
        $this->assertDatabaseEmpty('payables');
    }
}
