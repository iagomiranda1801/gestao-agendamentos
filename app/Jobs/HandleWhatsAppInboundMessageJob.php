<?php

namespace App\Jobs;

use App\Enums\CompanyModule;
use App\Enums\WhatsAppOutboundKind;
use App\Jobs\Concerns\DefersViaWhatsAppOutboundGate;
use App\Models\Company;
use App\Models\CompanySchedulingSetting;
use App\Models\CompanyWhatsAppInstance;
use App\Models\WhatsAppBotConversation;
use App\Services\Beauty\BeautyAIConversationService;
use App\Services\Beauty\BeautyFlowService;
use App\Services\Beauty\BeautyInboundEnvelope;
use App\Services\CarWash\CarWashBotService;
use App\Services\Company\CompanyModuleService;
use App\Services\Scheduling\CompanySchedulingSettingService;
use App\Services\ServiceOrders\Bot\AssistanceBotService;
use App\Services\Tattoo\TattooAIConversationService;
use App\Services\Tattoo\TattooWhatsAppBotService;
use App\Services\WhatsApp\Audio\AudioTranscription;
use App\Services\WhatsApp\Audio\WhatsAppAudioService;
use App\Services\WhatsApp\Bot\WhatsAppBookingBotService;
use App\Services\WhatsApp\Bot\WhatsAppOrderLinkBotService;
use App\Services\WhatsApp\EvolutionApiClient;
use App\Services\WhatsApp\WhatsAppHumanTakeover;
use App\Support\PhoneNormalizer;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Telescope\Telescope;
use RuntimeException;
use Throwable;

class HandleWhatsAppInboundMessageJob implements ShouldQueue
{
    use DefersViaWhatsAppOutboundGate;
    use Queueable;

    public function __construct(
        public string $instanceName,
        public string $remoteJid,
        public string $phone,
        public string $text,
        public ?string $messageId = null,
        public ?string $imageMime = null,
        public ?string $pushName = null,
        public ?string $audioMime = null,
        public ?int $audioSeconds = null,
        public ?int $audioBytes = null,
        public ?string $beautyEnvelope = null,
    ) {}

    /** Resultado da transcrição desta mensagem (só existe durante o handle). */
    private ?AudioTranscription $audio = null;

    private bool $beautyOnly = false;

    public function handle(
        WhatsAppBookingBotService $bot,
        EvolutionApiClient $client,
        CompanyModuleService $modules,
        CompanySchedulingSettingService $settingsService,
        WhatsAppOrderLinkBotService $orderLinkBot,
    ): void {
        if ($this->beautyEnvelope !== null) {
            Telescope::withoutRecording(function () use ($bot, $client, $modules, $settingsService, $orderLinkBot): void {
                try {
                    $inbound = BeautyInboundEnvelope::read($this->beautyEnvelope);
                    if ($inbound !== null) {
                        $message = new self(...$inbound);
                        $message->beautyOnly = true;
                        if ($this->job !== null) {
                            $message->setJob($this->job);
                        }
                        $message->handle($bot, $client, $modules, $settingsService, $orderLinkBot);
                    }
                    if (! $this->job?->isReleased()) {
                        BeautyInboundEnvelope::forget($this->beautyEnvelope);
                    }
                } catch (Throwable $exception) {
                    Log::warning('Beauty AI inbound processing failed.', ['error_type' => $exception::class]);
                    throw new RuntimeException('Falha ao processar uma mensagem do Beleza.');
                }
            });

            return;
        }

        if (trim($this->phone) === '' || trim($this->instanceName) === '') {
            return;
        }

        $instance = CompanyWhatsAppInstance::query()
            ->where('instance_name', $this->instanceName)
            ->first();

        $company = $this->resolveCompany($instance);

        if (! $company instanceof Company) {
            Log::info('WhatsApp bot: company not resolved for instance.', [
                'instance' => $this->instanceName,
                'phone' => $this->phone,
            ]);

            return;
        }

        if ($this->beautyOnly && (! $company->isSalon() || ! $company->schedulingSetting?->beauty_ai_enabled)) {
            return;
        }

        if ($company->isTechnicalAssistance()) {
            if ($instance && app(AssistanceBotService::class)->enabled($company)) {
                if ($this->applyAudio($company, $client)) {
                    return;
                }
                $this->runAiConversation($company, fn () => app(AssistanceBotService::class)->receive(
                    $company, $instance, $this->phone, $this->text, $this->messageId, $this->audio?->seconds,
                ));
            }

            return;
        }

        if ($company->isTattooStudio() && (bool) $settingsService->getOrCreate($company)->tattoo_ai_enabled) {
            if (! $company->is_active || ! $modules->hasModule($company, CompanyModule::WhatsApp)) {
                return;
            }
            if ($this->applyAudio($company, $client, replyOnFailure: false)) {
                return;
            }
            $this->runAiConversation($company, fn () => app(TattooAIConversationService::class)->handle($company, $instance, $this->remoteJid,
                $this->phone, $this->text, $this->messageId, $this->imageMime,
                app(WhatsAppHumanTakeover::class)->isPaused($this->instanceName, $this->phone), $this->pushName, $this->audio));

            return;
        }

        if ($company->isSalon() && (bool) $settingsService->getOrCreate($company)->beauty_ai_enabled) {
            $disabledReason = match (true) {
                ! $company->is_active => 'inactive_company',
                ! $modules->hasModule($company, CompanyModule::WhatsApp) => 'whatsapp_module_disabled',
                ! $modules->hasModule($company, CompanyModule::Scheduling) => 'scheduling_module_disabled',
                ! $instance => 'missing_instance',
                default => null,
            };
            if ($disabledReason !== null) {
                Log::info('WhatsApp beauty AI: disabled for company.', [
                    'company_id' => $company->getKey(),
                    'instance' => $this->instanceName,
                    'reason' => $disabledReason,
                ]);

                return;
            }
            if ($this->audioMime !== null && filled($this->messageId)
                && BeautyAIConversationService::hasHandledMessage($company, $this->messageId)) {
                return;
            }
            if ($this->applyAudio($company, $client, replyOnFailure: false, retainTranscript: false)) {
                return;
            }
            $this->runAiConversation($company, fn () => app(BeautyAIConversationService::class)->handle($company, $instance, $this->remoteJid,
                $this->phone, $this->text, $this->messageId, $this->imageMime,
                app(WhatsAppHumanTakeover::class)->isPaused($this->instanceName, $this->phone), $this->pushName, $this->audio));

            return;
        }

        if ($company->isCarWash() && app(CarWashBotService::class)->enabled($company)) {
            if (! $instance) {
                return;
            }
            if ($this->applyAudio($company, $client)) {
                return;
            }
            $this->runAiConversation($company, fn () => app(CarWashBotService::class)->receive(
                $company, $instance, $this->phone, $this->text, $this->messageId,
            ));

            return;
        }

        if ($this->humanIsHandlingConversation()) {
            return;
        }

        if ($orderLinkBot->prefersThisBot($company)) {
            if (! $orderLinkBot->canReply($company)) {
                Log::info('WhatsApp order-link bot: disabled for company.', [
                    'company_id' => $company->getKey(),
                    'instance' => $this->instanceName,
                ]);

                return;
            }

            if ($this->applyAudio($company, $client)) {
                return;
            }
            $reply = $orderLinkBot->handleIncoming($company, $this->phone, $this->text, $this->messageId);
            $this->sendReply($company, $client, $reply);

            return;
        }

        if ($company->isTattooStudio()) {
            $disabledReason = match (true) {
                ! $company->is_active => 'inactive_company',
                ! $modules->hasModule($company, CompanyModule::WhatsApp) => 'whatsapp_module_disabled',
                ! $modules->hasModule($company, CompanyModule::Scheduling) => 'scheduling_module_disabled',
                ! (bool) $settingsService->getOrCreate($company)->whatsapp_bot_enabled => 'bot_disabled',
                default => null,
            };
            if ($disabledReason !== null) {
                Log::info('WhatsApp tattoo bot: disabled for company.', [
                    'company_id' => $company->getKey(),
                    'instance' => $this->instanceName,
                    'reason' => $disabledReason,
                ]);

                return;
            }
            if ($this->applyAudio($company, $client)) {
                return;
            }
            $reply = app(TattooWhatsAppBotService::class)->handleIncoming($company, $instance, $this->remoteJid, $this->phone, $this->text, $this->messageId, $this->imageMime);
            $this->sendReply($company, $client, $reply);

            return;
        }

        if ($reason = $this->bookingBotDisabledReason($company, $modules, $settingsService)) {
            Log::info('WhatsApp bot: disabled for company.', [
                'company_id' => $company->getKey(),
                'instance' => $this->instanceName,
                'reason' => $reason,
            ]);

            return;
        }

        if ($this->applyAudio($company, $client)) {
            return;
        }

        $reply = $bot->handleIncoming(
            company: $company,
            instance: $instance,
            remoteJid: $this->remoteJid,
            rawPhone: $this->phone,
            text: $this->text,
            messageId: $this->messageId,
        );

        $this->sendReply($company, $client, $reply);
    }

    public function failed(): void
    {
        if ($this->beautyEnvelope !== null) {
            BeautyInboundEnvelope::forget($this->beautyEnvelope);
        }
    }

    /**
     * Se a mensagem é uma nota de voz sem texto, transcreve e usa a transcrição
     * como se o cliente tivesse digitado. Só é chamado depois de saber que o
     * bot vai atender, para não gastar com empresas sem o bot ligado.
     *
     * Retorna true quando o job deve parar aqui (voltou para a fila, ou o
     * áudio não pôde ser lido e o cliente já foi avisado).
     */
    protected function applyAudio(Company $company, EvolutionApiClient $client, bool $replyOnFailure = true, bool $retainTranscript = true): bool
    {
        if ($this->audioMime === null || trim($this->text) !== '' || blank($this->messageId)) {
            return false;
        }

        if ($this->audio === null) {
            try {
                $this->audio = app(WhatsAppAudioService::class)->transcribe(
                    $company, $this->instanceName, (string) $this->messageId, $this->audioSeconds, $this->audioBytes,
                    retainTranscript: $retainTranscript,
                );
            } catch (LockTimeoutException) {
                $this->release(5);

                return true;
            }
        }

        if ($this->audio->status === AudioTranscription::DUPLICATE) {
            return true;
        }

        if ($this->audio->isOk()) {
            $this->text = $this->audio->text;

            return false;
        }

        if (! $replyOnFailure) {
            return false;
        }

        if (Cache::add("wa:audio:notice:{$company->getKey()}:{$this->messageId}", true, now()->addDay())) {
            $this->sendReply($company, $client, $this->audio->notice());
        }

        return true;
    }

    protected function humanIsHandlingConversation(): bool
    {
        if (! app(WhatsAppHumanTakeover::class)->isPaused($this->instanceName, $this->phone)) {
            return false;
        }

        Log::info('WhatsApp bot: skipped, business is replying manually.', [
            'instance' => $this->instanceName,
            'phone' => $this->phone,
        ]);

        return true;
    }

    protected function resolveCompany(?CompanyWhatsAppInstance $instance): ?Company
    {
        if ($instance instanceof CompanyWhatsAppInstance) {
            return $instance->company;
        }

        // The scheduling settings also allow an Evolution instance to be configured
        // directly, without creating a CompanyWhatsAppInstance record.
        $settings = CompanySchedulingSetting::query()
            ->where('whatsapp_instance', $this->instanceName)
            ->limit(2)
            ->get();

        return $settings->count() === 1 ? $settings->first()->company : null;
    }

    protected function bookingBotDisabledReason(
        Company $company,
        CompanyModuleService $modules,
        CompanySchedulingSettingService $settingsService,
    ): ?string {
        if (! $company->is_active) {
            return 'inactive_company';
        }

        if (! $modules->hasModule($company, CompanyModule::WhatsApp)) {
            return 'whatsapp_module_disabled';
        }

        if (! $modules->hasModule($company, CompanyModule::Scheduling)) {
            return 'scheduling_module_disabled';
        }

        $settings = $settingsService->getOrCreate($company);

        if (! (bool) ($settings->public_booking_enabled ?? false)) {
            return 'public_booking_disabled';
        }

        if (! (bool) ($settings->whatsapp_bot_enabled ?? false)) {
            return 'bot_disabled';
        }

        if ($company->isSalon() && app(BeautyFlowService::class)->requiresTeamForBooking($company)) {
            return 'salon_team_booking';
        }

        return null;
    }

    protected function sendReply(Company $company, EvolutionApiClient $client, ?string $reply): void
    {
        if ($reply === null || trim($reply) === '') {
            return;
        }

        if ($this->humanIsHandlingConversation()) {
            return;
        }

        if (! $this->deferUntilOutboundSlot($company, WhatsAppOutboundKind::BotReply)) {
            Log::info('WhatsApp bot reply deferred.', [
                'company_id' => $company->getKey(),
                'retry_in_seconds' => $this->whatsappOutboundRetrySeconds,
            ]);

            return;
        }

        try {
            $client->sendText($this->instanceName, $this->phone, $reply);
            $this->rememberOutboundSuccess($company);
            if ($company->isTattooStudio() && (bool) $company->schedulingSetting?->tattoo_custom_flow_enabled
                && str_contains($reply, '?')) {
                WhatsAppBotConversation::query()->where('company_id', $company->getKey())
                    ->where('phone_normalized', PhoneNormalizer::normalize($this->phone))
                    ->where('last_incoming_message_id', $this->messageId)
                    ->where('menu_choice', 1)->whereNull('finished_at')
                    ->update(['last_bot_question_at' => now()]);
            }
        } catch (Throwable $exception) {
            Log::warning('WhatsApp bot reply failed.', [
                'company_id' => $company->getKey(),
                'error' => $exception->getMessage(),
            ]);
            $this->rememberOutboundFailureAndMaybeRethrow($company, $exception);
        }
    }

    /**
     * Mensagens seguidas do mesmo cliente esperam a anterior terminar; se a
     * trava demorar (Gemini lento), o job volta pra fila sem contar como erro,
     * em vez de estourar as tentativas e deixar a mensagem sem resposta.
     */
    private function runAiConversation(Company $company, callable $callback): void
    {
        try {
            $callback();
        } catch (LockTimeoutException) {
            Log::info('WhatsApp AI: conversation busy, message re-queued.', [
                'company_id' => $company->getKey(),
                'instance' => $this->instanceName,
                'message_id' => $this->messageId,
            ]);
            $this->release(5);
        }
    }
}
