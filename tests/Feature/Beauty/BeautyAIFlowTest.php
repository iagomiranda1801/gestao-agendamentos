<?php

namespace Tests\Feature\Beauty;

use App\Enums\AppointmentOrigin;
use App\Enums\CompanyModule;
use App\Enums\CompanyProfile;
use App\Enums\CompanyRole;
use App\Filament\App\Pages\BeautyAiFlowPage;
use App\Filament\App\Resources\TattooAiConversations\TattooAiConversationResource;
use App\Jobs\HandleWhatsAppInboundMessageJob;
use App\Jobs\SendWhatsAppAIReplyJob;
use App\Models\Appointment;
use App\Models\BeautyAiFlow;
use App\Models\Client;
use App\Models\Company;
use App\Models\CompanyWhatsAppInstance;
use App\Models\EvolutionWebhookEvent;
use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\Professional;
use App\Models\Service;
use App\Models\TattooAiConversation;
use App\Models\TattooAiMessage;
use App\Services\Beauty\BeautyAIConversationService;
use App\Services\Beauty\BeautyFlowDefinition;
use App\Services\Beauty\BeautyFlowService;
use App\Services\Beauty\BeautyInboundEnvelope;
use App\Services\Beauty\BeautyServiceMenu;
use App\Services\PublicBooking\OnlineBookingCatalogService;
use App\Services\PublicBooking\OnlineBookingService;
use App\Services\WhatsApp\Audio\AudioTranscription;
use App\Services\WhatsApp\WhatsAppHumanTakeover;
use App\Support\CompanyDateTime;
use App\Support\Segment;
use Carbon\CarbonImmutable;
use Database\Factories\ProfessionalServiceFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Concerns\CreatesPublicBookingFixtures;
use Tests\Concerns\CreatesSchedulingFixtures;
use Tests\TestCase;

class BeautyAIFlowTest extends TestCase
{
    use CreatesPublicBookingFixtures;
    use CreatesSchedulingFixtures;

    private string $phone = '5511988887777';

    /** @return array{0: Company, 1: CompanyWhatsAppInstance, 2: Service, 3: Professional} */
    private function setupBeauty(array $settings = []): array
    {
        $company = $this->createSchedulingCompany([
            'business_profile' => CompanyProfile::Salon,
            'enabled_modules' => [CompanyModule::Scheduling->value, CompanyModule::WhatsApp->value],
        ]);
        $setup = $this->createBookableSetup($company);
        $setup['service']->update(['name' => 'Corte feminino', 'price' => 80]);
        $this->enablePublicBooking($company, array_merge(['beauty_ai_enabled' => true, 'online_auto_confirm' => true,
            'ai_provider' => 'gemini', 'ai_model' => 'gemini-2.5-flash', 'ai_api_key' => 'test-key'], $settings));
        $instance = new CompanyWhatsAppInstance(['name' => 'Principal', 'instance_name' => 'beauty-test',
            'is_default' => true, 'status' => 'open']);
        $instance->company_id = $company->id;
        $instance->save();
        config(['services.gemini.api_key' => 'test-key', 'services.evolution.url' => 'https://evolution.test',
            'services.evolution.key' => 'test-key']);

        return [$company, $instance, $setup['service']->fresh(), $setup['professional']];
    }

    /** @param  list<array<string, mixed>>  $responses */
    private function fakeAi(array $responses): void
    {
        $queue = $responses;
        Http::fake(function (Request $request) use (&$queue) {
            if (str_contains($request->url(), 'generateContent')) {
                $next = array_shift($queue) ?? ['action' => 'ask', 'details' => [], 'reply' => ''];
                $next += ['scope' => 'salon', 'intent' => match ($next['action'] ?? null) {
                    'info' => 'information',
                    'handoff' => 'reception',
                    default => 'booking',
                }];

                return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($next)]]]]]]);
            }

            return Http::response(['key' => ['id' => 'sent-'.uniqid()]]);
        });
    }

    private function send($company, $instance, string $text, string $id): string
    {
        app(BeautyAIConversationService::class)->handle($company, $instance, $this->phone.'@s.whatsapp.net',
            $this->phone, $text, $id, null);

        return (string) TattooAiMessage::query()->where('provider_message_id', 'reply:'.$id)->value('body');
    }

    private function geminiCalls(): int
    {
        return Http::recorded(fn (Request $request) => str_contains($request->url(), 'generateContent'))->count();
    }

    public function test_whatsapp_product_menu_rechecks_price_and_stock_and_hands_off_the_purchase_to_the_salon(): void
    {
        [$company, $instance] = $this->setupBeauty();
        $company->update(['enabled_modules' => ['scheduling', 'whatsapp', 'stock']]);
        $admin = $this->createCompanyUser($company);
        $shampoo = Product::factory()->forCompany($company)->sellable()->create([
            'name' => 'Shampoo Hidratante', 'sale_price' => '59.90', 'description' => 'Frasco de 250 ml.',
            'available_for_beauty_ai' => true, 'notes' => 'Compra com fornecedor interno',
        ]);
        $balance = InventoryBalance::factory()->forProduct($shampoo)->create(['quantity_on_hand' => '17.0000']);
        Product::factory()->forCompany($company)->sellable()->create(['name' => 'Shampoo Privado']);

        $flows = app(BeautyFlowService::class);
        $draft = $flows->draft($company, $admin);
        $definition = $draft->draft;
        $definition['options'][] = ['label' => 'Ver produtos', 'destination' => 'products', 'enabled' => true];
        $definition['openings']['products'] = 'Conheça os produtos que temos no salão.';
        $flows->save($company, $admin, $definition, $draft->revision, publish: true);
        $this->fakeAi([]);
        config(['services.evolution.webhook_token' => 'test-token']);

        $inbound = function (string $id, string $message) use ($instance): string {
            $this->postJson('/webhooks/evolution?token=test-token', [
                'event' => 'messages.upsert',
                'instance' => $instance->instance_name,
                'data' => [
                    'key' => ['id' => $id, 'remoteJid' => $this->phone.'@s.whatsapp.net', 'fromMe' => false],
                    'message' => ['conversation' => $message],
                ],
            ])->assertOk();

            return Http::recorded(fn (Request $request) => str_contains($request->url(), '/message/sendText/'))->last()[0]['text'];
        };

        $this->assertStringContainsString('5. Ver produtos', $inbound('product-menu', 'Oi'));
        $list = $inbound('product-choice', '5');
        $this->assertStringContainsString('Conheça os produtos que temos no salão.', $list);
        $this->assertStringContainsString('Shampoo Hidratante — R$ 59,90', $list);
        $this->assertStringNotContainsString('Shampoo Privado', $list);

        $reply = $inbound('product-name', 'Quanto custa o Shampoo Hidratante?');
        $this->assertStringContainsString('Frasco de 250 ml.', $reply);
        $this->assertStringContainsString('Disponível no estoque do salão.', $reply);
        $this->assertStringNotContainsString('fornecedor interno', $reply);
        $this->assertStringNotContainsString('17', $reply);

        $shampoo->update(['sale_price' => '62.50']);
        $balance->forceFill(['quantity_on_hand' => '0.0000'])->save();
        $reply = $inbound('product-price-update', 'E o preço?');
        $this->assertStringContainsString('R$ 62,50', $reply);
        $this->assertStringContainsString('Esgotado no momento.', $reply);
        $balance->forceFill(['quantity_on_hand' => '2.0000'])->save();

        $this->assertStringContainsString('combinar a compra de Shampoo Hidratante', $inbound('product-purchase', 'Quero comprar'));
        $conversation = TattooAiConversation::query()->sole();
        $this->assertTrue($conversation->human_takeover);
        $this->assertSame('Shampoo Hidratante', $conversation->collected_data['beauty_purchase_product']);
        $this->assertSame('Atendimento do salão precisa da equipe', $admin->notifications()->sole()->data['title']);
        $this->assertSame(0, $this->geminiCalls());
        $this->assertDatabaseEmpty('sales');
        $this->assertDatabaseEmpty('orders');
        $this->assertSame('2.0000', $balance->fresh()->quantity_on_hand);

        $inbound('product-after-handoff', 'Tem shampoo?');
        $this->assertCount(5, Http::recorded(fn (Request $request) => str_contains($request->url(), '/message/sendText/')));
        $this->authenticateForAppTenant($admin, $company);
        $panel = Segment::panelId('salon');
        $this->get(Segment::baseUrl('salon').parse_url(TattooAiConversationResource::getUrl('view', ['record' => $conversation], panel: $panel), PHP_URL_PATH))
            ->assertOk()->assertSee('Interesse de compra')->assertSee('Shampoo Hidratante');
    }

    public function test_whatsapp_product_search_disambiguates_names_and_excludes_unpublished_and_other_company_items(): void
    {
        [$company, $instance] = $this->setupBeauty();
        $company->update(['enabled_modules' => ['scheduling', 'whatsapp', 'stock']]);
        $other = $this->createSchedulingCompany(['business_profile' => CompanyProfile::Salon]);
        $published = ['available_for_beauty_ai' => true, 'tracks_stock' => false, 'sale_price' => '39.90'];
        $oil = Product::factory()->forCompany($company)->sellable()->create($published + ['name' => 'Óleo Capilar Leve']);
        Product::factory()->forCompany($company)->sellable()->create($published + ['name' => 'Óleo Capilar Nutritivo']);
        Product::factory()->forCompany($company)->sellable()->inactive()->create($published + ['name' => 'Óleo Capilar Inativo']);
        Product::factory()->forCompany($company)->consumable()->create($published + ['name' => 'Óleo Capilar de Uso Interno']);
        Product::factory()->forCompany($other)->sellable()->create($published + ['name' => 'Óleo Capilar de Outro Salão']);
        $this->fakeAi([]);

        $list = $this->send($company, $instance, 'Vocês vendem óleo capilar?', 'product-similar');
        $this->assertStringContainsString('Óleo Capilar Leve', $list);
        $this->assertStringContainsString('Óleo Capilar Nutritivo', $list);
        $this->assertStringNotContainsString('Inativo', $list);
        $this->assertStringNotContainsString('Uso Interno', $list);
        $this->assertStringNotContainsString('Outro Salão', $list);

        $details = $this->send($company, $instance, 'Óleo Capilar Leve', 'product-specific');
        $this->assertStringContainsString('R$ 39,90', $details);
        $this->assertStringContainsString('Confirme a disponibilidade com a equipe.', $details);
        $oil->update(['available_for_beauty_ai' => false]);
        $this->assertStringContainsString('Não encontrei esse produto', $this->send($company, $instance, 'E o preço?', 'product-hidden-now'));
        $this->assertStringContainsString('Não encontrei esse produto', $this->send($company, $instance, 'Tem Óleo Capilar de Outro Salão?', 'product-foreign'));
        $this->assertStringContainsString('R$ 80,00', $this->send($company, $instance, 'Quanto custa o corte feminino?', 'product-still-serves'));
        $this->assertSame(0, $this->geminiCalls());
    }

    public function test_beauty_flow_editor_previews_five_published_stock_products_without_enabling_the_menu_by_default(): void
    {
        [$company] = $this->setupBeauty();
        $company->update(['enabled_modules' => ['scheduling', 'whatsapp', 'stock']]);
        $admin = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($admin, $company);
        $this->fakeAi([]);

        foreach (range(1, 6) as $number) {
            Product::factory()->forCompany($company)->sellable()->create([
                'name' => "Máscara Teste {$number}", 'available_for_beauty_ai' => true, 'sale_price' => '32.90',
            ]);
        }

        $definition = BeautyFlowDefinition::defaults();
        $this->assertStringNotContainsString('Ver produtos', BeautyFlowDefinition::menu($definition));
        $definition['options'][] = ['label' => 'Ver produtos', 'destination' => 'products', 'enabled' => true];

        Livewire::test(BeautyAiFlowPage::class)
            ->fillForm(['options' => $definition['options']])
            ->set('previewInput', '5')
            ->call('simulate')
            ->assertHasNoErrors()
            ->assertSee('5. Ver produtos')
            ->assertSee('Máscara Teste 5')
            ->assertDontSee('Máscara Teste 6')
            ->call('save', true)
            ->assertHasNoErrors();

        $this->assertSame('products', BeautyFlowDefinition::selection(app(BeautyFlowService::class)->published($company), '5'));
        $this->assertDatabaseEmpty('tattoo_ai_messages');
        Http::assertNothingSent();
    }

    public function test_phrase_is_not_used_as_name_and_real_name_registers_client(): void
    {
        [$company, $instance, $service] = $this->setupBeauty();
        $this->fakeAi([
            ['action' => 'save_details', 'details' => ['name' => 'Quero fazer um corte', 'service_id' => $service->id], 'reply' => ''],
            ['action' => 'save_details', 'details' => ['name' => 'Ana Souza'], 'reply' => ''],
        ]);

        $reply = $this->send($company, $instance, 'Oi, quero fazer um corte', 'n1');
        $this->assertStringContainsString('Qual seu nome?', $reply);
        $this->assertStringContainsString('Corte feminino', $reply);
        $this->assertDatabaseMissing('clients', ['phone_normalized' => $this->phone]);

        $reply = $this->send($company, $instance, 'Ana Souza', 'n2');
        $this->assertStringStartsWith('Prazer, Ana!', $reply);
        $conversation = TattooAiConversation::query()->firstOrFail();
        $this->assertSame('Ana Souza', $conversation->collected_data['name']);
        $this->assertDatabaseHas('clients', ['id' => $conversation->client_id, 'company_id' => $company->id,
            'name' => 'Ana Souza', 'phone_normalized' => $this->phone]);
    }

    public function test_service_is_matched_from_real_catalog_and_real_slots_are_offered(): void
    {
        [$company, $instance, $service, $professional] = $this->setupBeauty();
        Client::factory()->forCompany($company)->create(['name' => 'Ana Souza', 'phone' => $this->phone]);
        $this->fakeAi([
            ['action' => 'save_details', 'details' => ['service_id' => 99999], 'reply' => ''],
            ['action' => 'save_details', 'details' => ['service_id' => $service->id], 'reply' => ''],
        ]);

        $reply = $this->send($company, $instance, 'Quero fazer luzes', 's1');
        $this->assertStringContainsString('Qual serviço', $reply);
        $this->assertStringContainsString('1. Alongamento de cílios', $reply);
        $this->assertStringNotContainsString('Corte feminino', $reply);
        $this->assertArrayNotHasKey('service_id', TattooAiConversation::query()->firstOrFail()->collected_data);

        $reply = $this->send($company, $instance, 'Então um corte feminino', 's2');
        $conversation = TattooAiConversation::query()->firstOrFail();
        $offered = $conversation->collected_data['offered_slots'];
        $this->assertSame($service->id, $conversation->collected_data['service_id']);
        $this->assertSame('offering_slots', $conversation->status);
        $this->assertCount(3, $offered);
        $this->assertStringContainsString('Pra Corte feminino', $reply);
        $this->assertStringContainsString('tenho estes horários:', $reply);
        $catalog = app(OnlineBookingCatalogService::class);
        foreach ($offered as $slot) {
            $this->assertStringContainsString($slot['label'], $reply);
            $this->assertSame($professional->id, $slot['professional_id']);
            $date = CarbonImmutable::createFromFormat('Y-m-d', substr($slot['value'], 0, 10), 'America/Sao_Paulo')->startOfDay();
            $available = $catalog->getAvailableSlots($company, $service, $professional->id, $date)
                ->map(fn (CarbonImmutable $item) => $item->format('Y-m-d H:i'))->all();
            $this->assertContains($slot['value'], $available);
        }
    }

    public function test_confirmed_slot_creates_online_appointment_for_the_whatsapp_client(): void
    {
        [$company, $instance, $service, $professional] = $this->setupBeauty();
        $this->fakeAi([
            ['action' => 'save_details', 'details' => ['name' => 'Ana', 'service_id' => $service->id], 'reply' => ''],
            ['action' => 'choose_slot', 'details' => ['slot_option' => 2], 'reply' => ''],
        ]);

        $this->send($company, $instance, 'Oi, sou a Ana e quero cortar o cabelo', 'b1');
        $offered = TattooAiConversation::query()->firstOrFail()->collected_data['offered_slots'];
        $reply = $this->send($company, $instance, 'O segundo', 'b2');
        $this->assertStringContainsString('Posso confirmar?', $reply);
        $this->assertStringContainsString($offered[1]['label'], $reply);
        $this->assertStringContainsString('R$ 80,00', $reply);
        $this->assertDatabaseCount('appointments', 0);

        $reply = $this->send($company, $instance, 'Sim', 'b3');
        $this->assertSame(2, $this->geminiCalls(), 'A confirmação "sim" não precisa chamar a IA.');
        $this->assertStringStartsWith('Prontinho, Ana!', $reply);
        $appointment = Appointment::query()->where('company_id', $company->id)->sole();
        $this->assertSame(AppointmentOrigin::Online, $appointment->origin);
        $this->assertSame($professional->id, $appointment->professional_id);
        $this->assertSame($service->id, $appointment->service_id);
        $this->assertTrue((bool) $appointment->send_whatsapp_confirmation);
        $this->assertSame($offered[1]['value'], CompanyDateTime::utcToLocal($company, $appointment->start_at)->format('Y-m-d H:i'));
        $this->assertSame(1, Client::query()->where('company_id', $company->id)->where('phone_normalized', $this->phone)->count());
        $conversation = TattooAiConversation::query()->firstOrFail();
        $this->assertSame('converted_to_appointment', $conversation->status);
        $this->assertSame($appointment->id, $conversation->appointment_id);
        $this->assertSame($appointment->client_id, $conversation->client_id);
        $this->assertArrayNotHasKey('offered_slots', $conversation->collected_data);
    }

    public function test_slot_taken_meanwhile_is_not_booked_and_new_real_slots_are_offered(): void
    {
        [$company, $instance, $service, $professional] = $this->setupBeauty();
        $this->fakeAi([
            ['action' => 'save_details', 'details' => ['name' => 'Ana', 'service_id' => $service->id], 'reply' => ''],
        ]);
        $this->send($company, $instance, 'Sou a Ana, quero um corte', 't1');
        $this->send($company, $instance, '1', 't2');
        $taken = TattooAiConversation::query()->firstOrFail()->collected_data['selected_slot'];
        app(OnlineBookingService::class)->create($this->makeOnlineBookingData($company, $service->id, $professional->id,
            CompanyDateTime::parseLocal($company, substr($taken['value'], 0, 10), substr($taken['value'], 11, 5))));

        $reply = $this->send($company, $instance, 'pode confirmar', 't3');
        $this->assertStringContainsString('acabou de ser preenchido', $reply);
        $this->assertDatabaseCount('appointments', 1);
        $conversation = TattooAiConversation::query()->firstOrFail();
        $this->assertSame('offering_slots', $conversation->status);
        $this->assertNotContains($taken['value'], array_column($conversation->collected_data['offered_slots'], 'value'));
    }

    public function test_invented_price_or_time_from_model_is_never_sent_but_real_price_is(): void
    {
        [$company, $instance, $service] = $this->setupBeauty();
        Client::factory()->forCompany($company)->create(['name' => 'Ana Souza', 'phone' => $this->phone]);
        $this->fakeAi([
            ['action' => 'ask', 'details' => [], 'reply' => 'Fica R$ 50 e tenho amanhã às 10h!'],
            ['action' => 'info', 'details' => ['info_topic' => 'prices', 'service_id' => $service->id], 'reply' => 'Custa R$ 30'],
        ]);

        $reply = $this->send($company, $instance, 'Quanto é e quando tem?', 'p1');
        $this->assertStringNotContainsString('R$ 50', $reply);
        $this->assertStringNotContainsString('10h', $reply);
        $this->assertStringContainsString('Qual serviço', $reply);

        $reply = $this->send($company, $instance, 'Quanto custa o corte?', 'p2');
        $this->assertStringContainsString('Corte feminino fica R$ 80,00', $reply);
        $this->assertStringNotContainsString('R$ 30', $reply);
    }

    public function test_handoff_pauses_ai_and_following_messages_get_no_reply(): void
    {
        [$company, $instance] = $this->setupBeauty();
        Client::factory()->forCompany($company)->create(['name' => 'Ana Souza', 'phone' => $this->phone]);
        $this->fakeAi([['action' => 'handoff', 'details' => [], 'reply' => '']]);

        $reply = $this->send($company, $instance, 'Quero remarcar meu horário de sexta', 'h1');
        $this->assertStringStartsWith('Vou chamar a equipe', $reply);
        $this->assertDatabaseHas('tattoo_ai_messages', ['provider_message_id' => 'reply:h1', 'status' => 'sent']);
        $this->assertTrue(TattooAiConversation::query()->firstOrFail()->human_takeover);

        $this->send($company, $instance, 'Alô?', 'h2');
        $this->assertDatabaseMissing('tattoo_ai_messages', ['provider_message_id' => 'reply:h2']);
        $this->assertSame(0, $this->geminiCalls());
    }

    public function test_unknown_model_action_is_ignored_and_flow_continues(): void
    {
        [$company, $instance] = $this->setupBeauty();
        $this->fakeAi([['action' => 'delete_appointments', 'details' => [], 'reply' => 'ok']]);

        $reply = $this->send($company, $instance, 'Quero agendar para sexta', 'u1');
        $this->assertSame("Oi, tudo bem? 😊\n\nQual seu nome?", $reply);
        $this->assertDatabaseCount('appointments', 0);
        $this->assertFalse((bool) TattooAiConversation::query()->firstOrFail()->human_takeover);
    }

    public function test_job_routes_salon_to_ai_and_respects_whatsapp_takeover_pause(): void
    {
        [$company, $instance] = $this->setupBeauty();
        $this->fakeAi([['action' => 'ask', 'details' => [], 'reply' => '']]);
        app(WhatsAppHumanTakeover::class)->pause($instance->instance_name, $this->phone);

        app()->call([new HandleWhatsAppInboundMessageJob('beauty-test', $this->phone.'@s.whatsapp.net', $this->phone, 'Oi', 'job-1'), 'handle']);
        $this->assertDatabaseMissing('tattoo_ai_messages', ['provider_message_id' => 'job-1']);
        $this->assertDatabaseMissing('tattoo_ai_messages', ['provider_message_id' => 'reply:job-1']);
        Http::assertNothingSent();

        app(WhatsAppHumanTakeover::class)->resume($instance->instance_name, $this->phone);
        app()->call([new HandleWhatsAppInboundMessageJob('beauty-test', $this->phone.'@s.whatsapp.net', $this->phone, 'Oi', 'job-2'), 'handle']);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'sendText')
            && str_contains($request['text'], 'Como posso te ajudar hoje?'));
        $this->assertDatabaseCount('tattoo_ai_messages', 0);
    }

    public function test_salon_without_ai_enabled_keeps_the_current_bot(): void
    {
        [$company] = $this->setupBeauty(['beauty_ai_enabled' => false, 'whatsapp_bot_enabled' => true]);
        $this->fakeAi([]);

        app()->call([new HandleWhatsAppInboundMessageJob('beauty-test', $this->phone.'@s.whatsapp.net', $this->phone, 'oi', 'old-1'), 'handle']);
        $this->assertDatabaseCount('tattoo_ai_conversations', 0);
        $this->assertDatabaseHas('whatsapp_bot_conversations', ['company_id' => $company->id, 'phone_normalized' => $this->phone]);
        $this->assertSame(0, $this->geminiCalls());
    }

    public function test_published_menu_keeps_the_original_option_for_a_customer_who_already_received_it(): void
    {
        [$company, $instance] = $this->setupBeauty();
        $user = $this->createCompanyUser($company);
        $this->fakeAi([]);

        $this->send($company, $instance, 'Oi', 'menu-1');
        $this->assertDatabaseCount('tattoo_ai_conversations', 0);
        $this->assertDatabaseMissing('clients', ['phone_normalized' => $this->phone]);
        $definition = BeautyFlowDefinition::defaults();
        $definition['greeting'] = 'Olá! Aqui é do salão.';
        $definition['options'] = array_reverse($definition['options']);
        $definition['openings']['aftercare'] = 'Qual foi o procedimento?';
        app(BeautyFlowService::class)->save($company, $user, $definition, 1, publish: true);

        $this->assertSame(BeautyFlowDefinition::OPENINGS['aftercare'], $this->send($company, $instance, '1', 'menu-2'));
        $this->phone = '5511988887766';
        $this->send($company, $instance, 'Oi', 'menu-3');
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'sendText')
            && str_contains($request['text'], "Olá! Aqui é do salão.\n\n1. Quero falar de outro assunto"));
        $reply = $this->send($company, $instance, 'Já fiz um procedimento e tenho uma dúvida', 'menu-4');
        $this->assertSame('Qual foi o procedimento?', $reply);
        $this->assertSame(0, $this->geminiCalls());
    }

    public function test_published_team_mode_keeps_answering_questions_and_routes_the_old_menu_and_audio_to_the_team(): void
    {
        [$company, $instance] = $this->setupBeauty();
        $admin = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($admin, $company);
        $this->fakeAi([]);

        $this->send($company, $instance, 'Oi', 'team-menu');
        $page = Livewire::test(BeautyAiFlowPage::class)
            ->assertSee('Encaminhar para a equipe')
            ->set('data.booking_mode', BeautyFlowDefinition::BOOKING_TEAM)
            ->set('previewInput', '3')
            ->call('simulate')
            ->assertHasNoErrors()
            ->assertSet('previewReply', BeautyFlowDefinition::BOOKING_HANDOFF)
            ->call('save');
        $this->assertFalse(app(BeautyFlowService::class)->requiresTeamForBooking($company));
        $page->call('save', true)->assertHasNoErrors();

        $this->assertSame(BeautyFlowDefinition::BOOKING_HANDOFF, $this->send($company, $instance, '3', 'team-choice'));
        $this->assertDatabaseHas('tattoo_ai_messages', ['provider_message_id' => 'reply:team-choice', 'status' => 'sent']);

        $this->phone = '5511988887766';
        $this->assertStringContainsString('Corte feminino fica R$ 80,00',
            $this->send($company, $instance, 'Quanto custa o corte feminino?', 'team-price'));
        $audio = AudioTranscription::ok('Tem algum horário hoje?', 'test', null, null);
        app(BeautyAIConversationService::class)->handle($company, $instance, $this->phone.'@s.whatsapp.net',
            $this->phone, $audio->text, 'team-audio', 'audio/ogg', audio: $audio);
        $this->assertDatabaseHas('tattoo_ai_messages', ['provider_message_id' => 'team-audio', 'source' => 'audio']);
        $this->assertDatabaseHas('tattoo_ai_messages', [
            'provider_message_id' => 'reply:team-audio', 'body' => BeautyFlowDefinition::BOOKING_HANDOFF, 'status' => 'sent',
        ]);
        $this->assertSame(0, $this->geminiCalls());
        $this->assertDatabaseCount('appointments', 0);
        $this->assertSame(2, $admin->notifications()->count());
    }

    public function test_publishing_team_mode_suppresses_a_queued_offer_and_blocks_a_pending_confirmation(): void
    {
        [$company, $instance, $service] = $this->setupBeauty();
        $admin = $this->createCompanyUser($company);
        $this->fakeAi([
            ['action' => 'save_details', 'details' => ['name' => 'Ana', 'service_id' => $service->id]],
        ]);
        $this->send($company, $instance, 'Sou a Ana, quero um corte', 'team-start');
        Queue::fake([SendWhatsAppAIReplyJob::class]);
        config(['services.evolution.ai_reply_delay' => ['min_seconds' => 5, 'max_seconds' => 5]]);
        $reply = $this->send($company, $instance, '1', 'team-slot');
        $this->assertStringContainsString('Posso confirmar?', $reply);
        $pending = TattooAiMessage::query()->where('provider_message_id', 'reply:team-slot')->sole();
        $this->assertSame('pending', $pending->status);

        $definition = BeautyFlowDefinition::defaults();
        $definition['booking_mode'] = BeautyFlowDefinition::BOOKING_TEAM;
        app(BeautyFlowService::class)->save($company, $admin, $definition, 1, publish: true);
        $this->assertSame('suppressed', app(BeautyAIConversationService::class)->deliver($pending->id));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'sendText')
            && str_contains($request['text'], 'Posso confirmar?'));

        config(['services.evolution.ai_reply_delay' => ['min_seconds' => 0, 'max_seconds' => 0]]);
        $reply = $this->send($company, $instance, 'Pode confirmar', 'team-confirm');
        $this->assertSame(BeautyFlowDefinition::BOOKING_HANDOFF, $reply);
        $this->assertSame('human_takeover', TattooAiConversation::query()->sole()->status);
        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_a_legacy_greeting_that_asked_for_a_name_can_open_the_new_menu(): void
    {
        [$company, $instance] = $this->setupBeauty();
        TattooAiConversation::query()->create([
            'company_id' => $company->id, 'company_whatsapp_instance_id' => $instance->id,
            'phone_normalized' => $this->phone, 'remote_jid' => $this->phone.'@s.whatsapp.net',
            'collected_data' => ['asked_name' => true], 'last_interaction_at' => now(),
        ]);
        $this->fakeAi([]);

        $this->send($company, $instance, 'Oi', 'legacy-menu');

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'sendText')
            && str_contains($request['text'], 'Como posso te ajudar hoje?'));
        $this->assertDatabaseCount('tattoo_ai_messages', 0);
    }

    public function test_editor_previews_and_publishes_only_for_the_authorized_company(): void
    {
        [$company] = $this->setupBeauty();
        $admin = $this->createCompanyUser($company);
        $other = $this->createSchedulingCompany(['business_profile' => CompanyProfile::Salon]);
        $staff = $this->createCompanyUser($company, role: CompanyRole::Employee);
        $this->authenticateForAppTenant($admin, $company);
        $this->fakeAi([]);

        $page = Livewire::test(BeautyAiFlowPage::class)
            ->assertSee('Menu inicial')
            ->assertSee('Serviços apresentados no WhatsApp')
            ->set('data.greeting', 'Oi! Aqui é do nosso salão.')
            ->set('previewInput', '2')
            ->call('simulate')
            ->assertHasNoErrors()
            ->assertSee('Oi! Aqui é do nosso salão.')
            ->assertSee(BeautyFlowDefinition::OPENINGS['information']);
        $this->assertDatabaseCount('beauty_ai_flows', 0);
        $firstService = array_key_first($page->get('data.services'));
        $page->set("data.services.{$firstService}.label", 'Cílios do salão')
            ->call('simulate')->assertHasNoErrors()->assertSee('Cílios do salão')
            ->call('save', true)->assertHasNoErrors();
        $flows = app(BeautyFlowService::class);
        $this->assertSame('Oi! Aqui é do nosso salão.', $flows->published($company)['greeting']);
        $this->assertSame('Cílios do salão', BeautyServiceMenu::labels($flows->published($company))[0]);
        $this->assertSame(BeautyFlowDefinition::defaults(), $flows->published($other));
        $this->assertFalse($flows->allows($other, $admin));
        $this->assertFalse($flows->allows($company, $staff));
        $this->assertDatabaseCount('tattoo_ai_conversations', 0);
        Http::assertNothingSent();
    }

    public function test_the_public_service_list_groups_laser_variants_and_accepts_a_region_as_text(): void
    {
        [$company, $instance, $abdomen, $professional] = $this->setupBeauty();
        $abdomen->update(['name' => 'Depilação a laser - Abdômen']);
        $lip = Service::factory()->forCompany($company)->bookable()->active()->create(['name' => 'Depilação a laser buço', 'price' => 65]);
        ProfessionalServiceFactory::new()->forCompany($company)->create([
            'professional_id' => $professional->id, 'service_id' => $lip->id, 'is_active' => true,
        ]);
        $this->fakeAi([]);
        Client::factory()->forCompany($company)->create(['name' => 'Ana', 'phone' => $this->phone]);

        $reply = $this->send($company, $instance, 'Quero agendar', 'catalog-1');
        $this->assertStringContainsString(
            "1. Alongamento de cílios\n2. Depilação a laser\n3. Limpeza de pele\n4. Sobrancelhas\n5. Hidra Gloss",
            $reply,
        );
        $this->assertStringNotContainsString('Abdômen', $reply);
        $this->assertStringNotContainsString('buço', $reply);

        $definition = BeautyFlowDefinition::defaults();
        $definition['services'] = array_reverse($definition['services']);
        app(BeautyFlowService::class)->save($company, $this->createCompanyUser($company), $definition, 1, publish: true);
        $reply = $this->send($company, $instance, '2', 'catalog-2');
        $this->assertStringContainsString('Qual região você quer tratar?', $reply);
        $this->assertStringContainsString('Abdômen', $reply);
        $this->assertStringContainsString('buço', $reply);
        $this->assertStringNotContainsString('Hidra Gloss', $reply);

        $reply = $this->send($company, $instance, 'buço', 'catalog-3');
        $this->assertStringContainsString('Pra Depilação a laser buço', $reply);
        $this->assertSame($lip->id, TattooAiConversation::query()->sole()->collected_data['service_id']);
        $this->assertSame(0, $this->geminiCalls());
    }

    public function test_a_published_public_name_can_point_to_a_differently_named_catalog_service(): void
    {
        [$company, $instance, $service] = $this->setupBeauty();
        $service->update(['name' => 'D-013 Especial']);
        $definition = BeautyFlowDefinition::defaults();
        $definition['services'] = [['label' => 'Laser facial', 'service_ids' => [$service->id]]];
        app(BeautyFlowService::class)->save($company, $this->createCompanyUser($company), $definition, 1, publish: true);
        $this->fakeAi([]);

        $reply = $this->send($company, $instance, 'Quais serviços vocês fazem?', 'public-1');
        $this->assertStringContainsString('1. Laser facial', $reply);
        $this->assertStringNotContainsString('D-013', $reply);
        $this->assertStringNotContainsString('Hidra Gloss', $reply);
        $this->send($company, $instance, 'Laser facial', 'public-2');
        $this->assertSame($service->id, TattooAiConversation::query()->sole()->collected_data['beauty_information_service_id']);
    }

    public function test_an_existing_published_flow_receives_the_default_service_list(): void
    {
        [$company, $instance] = $this->setupBeauty();
        $legacyFlow = BeautyFlowDefinition::defaults();
        unset($legacyFlow['services']);
        $legacyFlow['greeting'] = 'Oi, aqui é da recepção.';
        BeautyAiFlow::query()->create(['company_id' => $company->id, 'draft' => $legacyFlow, 'published' => $legacyFlow]);
        $this->fakeAi([]);

        $reply = $this->send($company, $instance, 'Quais procedimentos vocês fazem?', 'legacy-list');

        $this->assertStringContainsString('1. Alongamento de cílios', $reply);
        $this->assertStringContainsString('5. Hidra Gloss', $reply);
        $this->assertSame('Oi, aqui é da recepção.', app(BeautyFlowService::class)->published($company)['greeting']);
        $this->assertSame(0, $this->geminiCalls());
    }

    public function test_lookup_answers_from_the_senders_salon_appointment_and_month_without_showing_services(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-09 10:00:00', 'America/Sao_Paulo'));
        [$company, $instance, $service, $professional] = $this->setupBeauty();
        $service->update(['name' => 'Depilação a laser buço']);
        $client = Client::factory()->forCompany($company)->create(['phone' => '11988887777']);
        $someoneElse = Client::factory()->forCompany($company)->create(['phone' => '11987654321']);
        $other = $this->createBookableSetup();
        $other['client']->update(['phone' => $this->phone]);
        $otherService = Service::factory()->forCompany($company)->create(['name' => 'Limpeza de pele']);
        $makeAppointment = function (Client $person, Professional $provider, Service $item, string $date, bool $cancelled = false): void {
            $salon = $person->company;
            $start = CompanyDateTime::localToUtc($salon, CompanyDateTime::parseLocal($salon, $date, '10:30'));
            $factory = Appointment::factory()->forCompany($salon);
            ($cancelled ? $factory->cancelled() : $factory->confirmed())->create([
                'client_id' => $person->id, 'professional_id' => $provider->id, 'service_id' => $item->id,
                'service_name_snapshot' => $item->name, 'start_at' => $start, 'end_at' => $start->addHour(),
            ]);
        };
        $makeAppointment($client, $professional, $service, '2026-12-15');
        $makeAppointment($client, $professional, $service, '2026-12-13', cancelled: true);
        $makeAppointment($client, $professional, $service, '2027-01-15');
        $makeAppointment($client, $professional, $otherService, '2026-12-14');
        $makeAppointment($someoneElse, $professional, $service, '2026-12-16');
        $makeAppointment($other['client'], $other['professional'], $other['service'], '2026-12-17');
        $this->fakeAi([]);

        $reply = $this->send($company, $instance, 'Para quando ficou o meu dia da depilação esse mês?', 'lookup-1');
        $this->assertStringContainsString('Depilação a laser buço', $reply);
        $this->assertStringContainsString('terça-feira, 15/12/2026 às 10:30', $reply);
        foreach (['13/12/2026', '14/12/2026', '16/12/2026', '17/12/2026', '15/01/2027', '1. Alongamento', 'Qual serviço'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $reply);
        }
        $this->assertSame(0, $this->geminiCalls());
        $this->assertDatabaseCount('appointments', 6);
    }

    public function test_lookup_with_no_matching_number_does_not_disclose_or_offer_new_services(): void
    {
        [$company, $instance] = $this->setupBeauty();
        $this->fakeAi([]);

        $reply = $this->send($company, $instance, 'Que dia é meu horário?', 'lookup-miss');
        $this->assertStringContainsString('Não encontrei um horário marcado', $reply);
        $this->assertStringNotContainsString('Qual serviço', $reply);
        $this->assertSame(0, $this->geminiCalls());
    }

    public function test_lookup_with_a_shared_number_hands_off_without_disclosing_a_schedule(): void
    {
        [$company, $instance, $service, $professional] = $this->setupBeauty();
        $client = Client::factory()->forCompany($company)->create(['phone' => $this->phone]);
        Client::factory()->forCompany($company)->create(['phone' => '11988887777']);
        Appointment::factory()->forCompany($company)->confirmed()->create([
            'client_id' => $client->id, 'professional_id' => $professional->id, 'service_id' => $service->id,
            'service_name_snapshot' => 'Agendamento reservado',
        ]);
        $this->fakeAi([]);

        $reply = $this->send($company, $instance, 'Qual é a data do meu agendamento?', 'lookup-shared');
        $this->assertStringContainsString('Vou chamar a equipe', $reply);
        $this->assertStringNotContainsString('Agendamento reservado', $reply);
        $this->assertTrue(TattooAiConversation::query()->sole()->human_takeover);
        $this->assertSame(0, $this->geminiCalls());
    }

    public function test_direct_booking_keeps_day_and_slot_when_an_unrelated_message_arrives(): void
    {
        [$company, $instance, $service] = $this->setupBeauty();
        $service->update(['name' => 'Manicure']);
        Client::factory()->forCompany($company)->create(['name' => 'Ana Souza', 'phone' => $this->phone]);
        $this->fakeAi([
            ['scope' => 'uncertain', 'action' => 'ask'],
            ['scope' => 'outside'],
        ]);

        $reply = $this->send($company, $instance, 'Quero manicure sexta', 'direct-1');
        $conversation = TattooAiConversation::query()->sole();
        $data = $conversation->collected_data;
        $this->assertSame($service->id, $data['service_id']);
        $this->assertTrue(CarbonImmutable::parse($data['date'])->isFriday());
        $this->assertStringContainsString('Pra Manicure', $reply);
        $this->assertStringNotContainsString('Como posso te ajudar hoje?', $reply);

        $this->send($company, $instance, 'Explique como funciona um buraco negro', 'direct-2');
        $this->assertDatabaseMissing('tattoo_ai_messages', ['provider_message_id' => 'direct-2']);
        $this->assertSame($data, $conversation->fresh()->collected_data);

        $this->send($company, $instance, 'Menu', 'direct-menu');
        $this->assertDatabaseMissing('tattoo_ai_messages', ['provider_message_id' => 'direct-menu']);
        $reply = $this->send($company, $instance, '2', 'direct-3');
        $this->assertStringContainsString($data['offered_slots'][1]['label'], $reply);
        $this->assertStringContainsString('Posso confirmar?', $reply);
    }

    public function test_other_subject_only_enters_history_once_linked_to_the_salon(): void
    {
        [$company, $instance] = $this->setupBeauty(['beauty_ai_prompt' => 'Endereço do salão: Rua das Flores.']);
        $this->fakeAi([['action' => 'info', 'details' => ['info_topic' => 'other'], 'reply' => 'Estamos na Rua das Flores.']]);
        $this->send($company, $instance, 'Oi', 'other-1');
        $this->send($company, $instance, '4', 'other-2');
        $this->send($company, $instance, 'Qual a previsão do tempo amanhã?', 'other-3');
        $this->assertDatabaseCount('tattoo_ai_conversations', 0);

        $this->assertSame('Estamos na Rua das Flores.', $this->send($company, $instance, 'Qual é o endereço do salão?', 'other-4'));
        $this->assertDatabaseCount('tattoo_ai_messages', 2);
        $this->assertDatabaseMissing('clients', ['phone_normalized' => $this->phone]);
    }

    public function test_aftercare_uses_registered_guidance_and_notifies_the_team_when_review_is_needed(): void
    {
        $guidance = 'Use somente o xampu recomendado pela equipe.';
        [$company, $instance] = $this->setupBeauty(['beauty_ai_prompt' => $guidance]);
        $admin = $this->createCompanyUser($company);
        $this->fakeAi([
            ['intent' => 'aftercare', 'action' => 'info', 'details' => ['info_topic' => 'other'], 'reply' => $guidance],
            ['intent' => 'aftercare', 'action' => 'info', 'details' => ['info_topic' => 'other'], 'reply' => 'Tome um remédio.'],
        ]);

        $this->assertSame($guidance, $this->send($company, $instance, 'Fiz corte feminino, qual xampu uso?', 'care-1'));
        $reply = $this->send($company, $instance, 'Fiz corte feminino e estou com queimadura', 'care-2');
        $this->assertStringContainsString('vou chamar a equipe', $reply);
        $this->assertStringNotContainsString('remédio', $reply);
        $this->assertTrue(TattooAiConversation::query()->sole()->human_takeover);
        $this->assertSame('Atendimento do salão precisa da equipe', $admin->notifications()->sole()->data['title']);
    }

    public function test_unrelated_audio_leaves_no_transcript_in_cache_or_history(): void
    {
        [$company, $instance] = $this->setupBeauty();
        $company->update(['enabled_modules' => ['scheduling', 'whatsapp', 'audio_transcription'], 'audio_key_source' => 'platform']);
        config([
            'services.openrouter.api_key' => 'audio-test-key',
            'services.openrouter.base_url' => 'https://openrouter.test/api/v1',
        ]);
        Http::fake([
            'evolution.test/chat/getBase64FromMediaMessage/*' => Http::response([
                'base64' => base64_encode('OggS-test-audio'), 'mimetype' => 'audio/ogg',
            ]),
            'openrouter.test/*' => Http::response([
                'choices' => [['message' => ['content' => 'Qual a previsão do tempo amanhã?']]],
            ]),
            'evolution.test/message/sendText/*' => Http::response(['key' => ['id' => 'audio-sent']]),
        ]);
        $payload = [
            'event' => 'messages.upsert',
            'instance' => $instance->instance_name,
            'data' => [
                'key' => ['id' => 'privacy-audio', 'remoteJid' => $this->phone.'@s.whatsapp.net', 'fromMe' => false],
                'message' => ['audioMessage' => ['mimetype' => 'audio/ogg', 'seconds' => 7, 'fileLength' => 4000]],
            ],
        ];
        config(['services.evolution.webhook_token' => 'test-token']);
        $this->postJson('/webhooks/evolution?token=test-token', $payload)->assertOk();
        $this->postJson('/webhooks/evolution?token=test-token', $payload)->assertOk();

        $this->assertCount(1, Http::recorded(fn (Request $request) => str_contains($request->url(), 'openrouter.test')));
        $this->assertFalse(Cache::has("wa:audio:{$company->id}:privacy-audio"));
        $this->assertDatabaseCount('beauty_ai_inbound_envelopes', 0);
        $this->assertDatabaseCount('tattoo_ai_conversations', 0);
        $this->assertDatabaseCount('tattoo_ai_messages', 0);
    }

    public function test_beauty_webhook_keeps_an_encrypted_reference_and_purges_content(): void
    {
        [$company, $instance] = $this->setupBeauty();
        config(['queue.default' => 'database']);
        $this->fakeAi([['scope' => 'outside']]);
        $text = 'Explique como funciona um buraco negro';
        $payload = [
            'event' => 'messages.upsert',
            'instance' => $instance->instance_name,
            'data' => [
                'key' => ['id' => 'private-1', 'remoteJid' => $this->phone.'@s.whatsapp.net', 'fromMe' => false],
                'message' => ['conversation' => $text],
            ],
        ];
        config(['services.evolution.webhook_token' => 'test-token']);
        $this->postJson('/webhooks/evolution?token=test-token', $payload)->assertOk();

        $this->assertDatabaseHas('evolution_webhook_events', ['message_id' => 'private-1']);
        $event = EvolutionWebhookEvent::query()->where('message_id', 'private-1')->firstOrFail();
        $this->assertSame(['redacted' => true, 'data' => ['key' => ['fromMe' => false]]], $event->payload);
        $this->assertTrue(request()->attributes->getBoolean('redact_evolution_diagnostics'));
        $this->assertDatabaseCount('jobs', 1);
        $serialized = json_decode(DB::table('jobs')->sole()->payload, true, flags: JSON_THROW_ON_ERROR)['data']['command'];
        $this->assertStringNotContainsString($text, $serialized);
        $this->assertStringNotContainsString($this->phone, $serialized);
        $queued = unserialize($serialized, ['allowed_classes' => [HandleWhatsAppInboundMessageJob::class]]);
        $this->assertInstanceOf(HandleWhatsAppInboundMessageJob::class, $queued);
        $this->assertSame($text, BeautyInboundEnvelope::read($queued->beautyEnvelope)['text']);

        app()->call([$queued, 'handle']);
        $this->assertDatabaseCount('beauty_ai_inbound_envelopes', 0);
        $this->assertDatabaseCount('tattoo_ai_messages', 0);
        $this->assertFalse(Cache::has("wa:audio:{$company->id}:private-1"));

        $expired = BeautyInboundEnvelope::store(['text' => $text]);
        $this->travel(31)->minutes();
        $this->assertNull(BeautyInboundEnvelope::read($expired));
        BeautyInboundEnvelope::prune();
        $this->assertDatabaseCount('beauty_ai_inbound_envelopes', 0);
    }

    public function test_beauty_replies_to_the_phone_alternate_of_a_lid_and_logs_the_outbound_id(): void
    {
        [$company, $instance] = $this->setupBeauty(['beauty_ai_prompt' => 'Endereço do salão: Rua das Flores.']);
        $this->fakeAi([['action' => 'info', 'details' => ['info_topic' => 'other'], 'reply' => 'Estamos na Rua das Flores.']]);
        Log::spy();
        config(['services.evolution.webhook_token' => 'test-token']);
        $this->postJson('/webhooks/evolution?token=test-token', [
            'event' => 'messages.upsert',
            'instance' => $instance->instance_name,
            'data' => [
                'key' => ['id' => 'in-lid', 'remoteJid' => '123456789012345@lid',
                    'remoteJidAlt' => $this->phone.'@s.whatsapp.net', 'fromMe' => false],
                'message' => ['conversation' => 'Qual é o endereço do salão?'],
            ],
        ])->assertOk();

        $conversation = TattooAiConversation::query()->sole();
        $this->assertSame($this->phone, $conversation->phone_normalized);
        $this->assertSame('sent', $conversation->messages()->where('direction', 'out')->sole()->status);
        [$request, $response] = Http::recorded(fn (Request $request) => str_contains($request->url(), '/message/sendText/'))->sole();
        $this->assertSame($this->phone, $request['number']);
        $this->assertSame('Estamos na Rua das Flores.', $request['text']);
        Log::shouldHaveReceived('info')->with('Beauty AI reply accepted by Evolution.', [
            'company_id' => $company->id, 'conversation_id' => $conversation->id,
            'message_id' => 'in-lid', 'outbound_message_id' => $response->json('key.id'),
        ])->once();
    }

    public function test_beauty_does_not_send_to_the_digits_of_a_lid_without_a_phone_alternate(): void
    {
        [, $instance] = $this->setupBeauty();
        $this->fakeAi([]);
        config(['services.evolution.webhook_token' => 'test-token']);

        $this->postJson('/webhooks/evolution?token=test-token', [
            'event' => 'messages.upsert',
            'instance' => $instance->instance_name,
            'data' => [[
                'key' => ['id' => 'in-unmapped-lid', 'remoteJid' => '123456789012345@lid',
                    'remoteJidAlt' => '123456789012345@lid', 'fromMe' => false],
                'message' => ['conversation' => 'Oi'],
            ]],
        ])->assertOk();

        Http::assertNothingSent();
        $this->assertDatabaseHas('evolution_webhook_events', ['message_id' => 'in-unmapped-lid']);
    }

    public function test_salon_admin_sees_ai_conversations_with_appointment_card(): void
    {
        [$company, $instance] = $this->setupBeauty();
        $user = $this->createCompanyUser($company);
        $conversation = TattooAiConversation::query()->create(['company_id' => $company->id,
            'company_whatsapp_instance_id' => $instance->id, 'phone_normalized' => $this->phone,
            'remote_jid' => $this->phone.'@s.whatsapp.net', 'collected_data' => ['service_name' => 'Corte feminino']]);
        $this->authenticateForAppTenant($user, $company);
        $panel = Segment::panelId('salon');
        $base = Segment::baseUrl('salon');
        $this->get($base.parse_url(TattooAiConversationResource::getUrl('index', panel: $panel), PHP_URL_PATH))
            ->assertOk()->assertSee($this->phone);
        $this->get($base.parse_url(TattooAiConversationResource::getUrl('view', ['record' => $conversation], panel: $panel), PHP_URL_PATH))
            ->assertOk()->assertSee('Agendamento')->assertSee('Corte feminino')->assertDontSee('Pedido de tatuagem');
    }
}
