<?php

namespace App\Services\WhatsApp;

use App\Enums\WhatsAppCampaignRecipientStatus;
use App\Jobs\HandleWhatsAppInboundMessageJob;
use App\Jobs\TranscribeWhatsAppAudioJob;
use App\Models\CompanySchedulingSetting;
use App\Models\CompanyWhatsAppInstance;
use App\Models\EvolutionWebhookEvent;
use App\Models\WhatsAppCampaignRecipient;
use App\Services\Beauty\BeautyInboundEnvelope;
use App\Services\Tattoo\TattooManualQuoteService;
use App\Services\WhatsApp\Campaigns\WhatsAppCampaignService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Laravel\Telescope\Telescope;

class EvolutionWebhookService
{
    public function __construct(
        protected WhatsAppCampaignService $campaigns,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handle(array $payload, ?bool $privateBeauty = null): EvolutionWebhookEvent
    {
        $privateBeauty ??= $this->isPrivateBeautyInstance($this->stringValue(Arr::get($payload, 'instance')));

        return $privateBeauty
            ? Telescope::withoutRecording(fn (): EvolutionWebhookEvent => $this->recordAndDispatch($payload, true))
            : $this->recordAndDispatch($payload, false);
    }

    public function isPrivateBeautyInstance(?string $instance): bool
    {
        if (blank($instance)) {
            return false;
        }
        $registered = CompanyWhatsAppInstance::query()->where('instance_name', $instance)->first();
        if ($registered !== null) {
            return (bool) ($registered->company?->isSalon() && $registered->company->schedulingSetting?->beauty_ai_enabled);
        }
        $settings = CompanySchedulingSetting::query()->where('whatsapp_instance', $instance)->limit(2)->get();

        return $settings->count() === 1 && $settings->first()->beauty_ai_enabled && $settings->first()->company?->isSalon();
    }

    private function recordAndDispatch(array $payload, bool $privateBeauty): EvolutionWebhookEvent
    {
        $event = EvolutionWebhookEvent::create([
            'event' => $this->stringValue(Arr::get($payload, 'event')),
            'instance' => $this->stringValue(Arr::get($payload, 'instance')),
            'message_id' => $this->messageId($payload),
            'provider_status' => $this->providerStatus($payload),
            'remote_jid' => $this->remoteJid($payload),
            'payload' => $privateBeauty ? [
                'redacted' => true,
                'data' => ['key' => ['fromMe' => Arr::get($payload, 'data.key.fromMe')
                    ?? Arr::get($payload, 'data.0.key.fromMe') ?? Arr::get($payload, 'key.fromMe')]],
            ] : $payload,
        ]);

        $this->updateCampaignRecipient($event, $payload);
        $this->maybeDispatchInboundBot($event, $payload, $privateBeauty);

        return $event->refresh();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function maybeDispatchInboundBot(EvolutionWebhookEvent $event, array $payload, bool $privateBeauty = false): void
    {
        $this->maybePauseBotForManualReply($event, $payload, $privateBeauty);

        if (! $this->isInboundUserMessage($payload)) {
            return;
        }

        $remoteJid = (string) ($event->remote_jid ?? '');

        if ($remoteJid === '' || str_ends_with($remoteJid, '@g.us')) {
            return;
        }

        $instance = (string) ($event->instance ?? '');

        if ($instance === '') {
            return;
        }

        $phone = $this->extractPhone($remoteJid, $payload);

        if ($phone === '') {
            if (str_ends_with($remoteJid, '@lid')) {
                Log::warning('Evolution inbound LID has no phone-number alternate.', [
                    'event_id' => $event->id,
                    'message_id' => $event->message_id,
                ]);
            }

            return;
        }

        $text = $this->extractText($payload);
        $audio = $text === '' ? $this->audioInfo($payload) : null;
        if (! $privateBeauty) {
            $manualQuotes = app(TattooManualQuoteService::class);
            if ($audio !== null && $manualQuotes->isArtistPhone($instance, $phone)) {
                $this->dispatchAudioJob($event, $instance, $phone, $audio, TranscribeWhatsAppAudioJob::ARTIST_REPLY);

                return;
            }
            if ($manualQuotes->handleArtistMessage($instance, $phone, $text)) {
                return;
            }
        }

        app(WhatsAppHumanTakeover::class)->rememberInbound($instance, $phone);

        $inbound = [
            'instanceName' => $instance,
            'remoteJid' => $remoteJid,
            'phone' => $phone,
            'text' => $privateBeauty ? mb_substr($text, 0, 4000) : $text,
            'messageId' => (string) ($event->message_id ?? ''),
            'imageMime' => $this->imageMime($payload),
            'pushName' => $this->pushName($payload),
            'audioMime' => $audio['mime'] ?? null,
            'audioSeconds' => $audio['seconds'] ?? null,
            'audioBytes' => $audio['bytes'] ?? null,
        ];
        if ($privateBeauty) {
            $reference = BeautyInboundEnvelope::store($inbound);
            HandleWhatsAppInboundMessageJob::dispatch('', '', '', '', beautyEnvelope: $reference);

            return;
        }

        HandleWhatsAppInboundMessageJob::dispatch(...$inbound);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function isInboundUserMessage(array $payload): bool
    {
        $event = strtolower((string) Arr::get($payload, 'event'));

        if (! in_array($event, ['messages.upsert', 'messages-upsert'], true)) {
            return false;
        }

        $fromMe = Arr::get($payload, 'data.key.fromMe')
            ?? Arr::get($payload, 'data.0.key.fromMe')
            ?? Arr::get($payload, 'key.fromMe');

        return $fromMe === false || $fromMe === 0 || $fromMe === '0' || $fromMe === 'false';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function extractText(array $payload): string
    {
        $candidates = [
            'data.message.conversation',
            'data.0.message.conversation',
            'data.message.extendedTextMessage.text',
            'data.message.imageMessage.caption',
            'data.0.message.imageMessage.caption',
            'data.message.documentMessage.caption',
            'data.0.message.documentMessage.caption',
            'data.message.documentWithCaptionMessage.message.documentMessage.caption',
            'data.0.message.documentWithCaptionMessage.message.documentMessage.caption',
            'data.0.message.extendedTextMessage.text',
            'data.message.buttonsResponseMessage.selectedDisplayText',
            'data.message.listResponseMessage.title',
            'data.text',
            'message.conversation',
            'message.extendedTextMessage.text',
        ];

        foreach ($candidates as $key) {
            $value = Arr::get($payload, $key);

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * Nota de voz (audioMessage, com ptt = gravada na hora) da mensagem.
     *
     * @param  array<string, mixed>  $payload
     * @return array{mime: string, seconds: ?int, bytes: ?int}|null
     */
    protected function audioInfo(array $payload): ?array
    {
        foreach (['data.message.audioMessage', 'data.0.message.audioMessage'] as $path) {
            $audio = Arr::get($payload, $path);

            if (! is_array($audio)) {
                continue;
            }

            $mime = is_string($audio['mimetype'] ?? null) ? strtolower(trim(explode(';', $audio['mimetype'], 2)[0])) : 'audio/ogg';
            $seconds = $audio['seconds'] ?? null;
            $bytes = $audio['fileLength'] ?? null;

            return [
                'mime' => $mime !== '' ? $mime : 'audio/ogg',
                'seconds' => is_numeric($seconds) ? (int) $seconds : null,
                'bytes' => is_numeric($bytes) ? (int) $bytes : null,
            ];
        }

        return null;
    }

    /**
     * @param  array{mime: string, seconds: ?int, bytes: ?int}  $audio
     */
    protected function dispatchAudioJob(EvolutionWebhookEvent $event, string $instance, string $phone, array $audio, string $purpose): void
    {
        if (blank($event->message_id)) {
            return;
        }

        TranscribeWhatsAppAudioJob::dispatch(
            instanceName: $instance,
            phone: $phone,
            messageId: (string) $event->message_id,
            purpose: $purpose,
            audioSeconds: $audio['seconds'],
            audioBytes: $audio['bytes'],
        );
    }

    protected function imageMime(array $payload): ?string
    {
        foreach (['data.message', 'data.0.message'] as $root) {
            foreach ([$root.'.imageMessage', $root.'.documentMessage', $root.'.documentWithCaptionMessage.message.documentMessage'] as $path) {
                $mime = Arr::get($payload, $path.'.mimetype');
                $mime = is_string($mime) ? strtolower(trim(explode(';', $mime, 2)[0])) : null;
                if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true)) {
                    return $mime;
                }

                if ($mime === 'application/octet-stream') {
                    $filename = (string) Arr::get($payload, $path.'.fileName', '');
                    $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
                    $inferred = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'pdf' => 'application/pdf'][$extension] ?? null;
                    if ($inferred !== null) {
                        return $inferred;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Mensagem enviada pelo proprio WhatsApp da empresa (celular, Web) que nao
     * foi o sistema que mandou: alguem da equipe assumiu, entao o bot se cala.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function maybePauseBotForManualReply(EvolutionWebhookEvent $event, array $payload, bool $privateBeauty = false): void
    {
        $eventName = strtolower((string) Arr::get($payload, 'event'));

        if (! in_array($eventName, ['messages.upsert', 'messages-upsert'], true)) {
            return;
        }

        $fromMe = Arr::get($payload, 'data.key.fromMe')
            ?? Arr::get($payload, 'data.0.key.fromMe')
            ?? Arr::get($payload, 'key.fromMe');

        if (! ($fromMe === true || $fromMe === 1 || $fromMe === '1' || $fromMe === 'true')) {
            return;
        }

        $remoteJid = (string) ($event->remote_jid ?? '');
        $instance = (string) ($event->instance ?? '');

        if ($remoteJid === '' || $instance === '' || str_ends_with($remoteJid, '@g.us') || str_starts_with($remoteJid, 'status@')) {
            return;
        }

        $phone = $this->extractPhone($remoteJid, $payload);

        if ($phone === '') {
            return;
        }

        $manualQuotes = app(TattooManualQuoteService::class);

        // Conversa com o próprio tatuador (avisos de orçamento): não pausa nada.
        if (! $privateBeauty && $manualQuotes->isArtistPhone($instance, $phone)) {
            return;
        }

        $takeover = app(WhatsAppHumanTakeover::class);

        if ($takeover->isBotEcho($instance, $phone, $this->extractText($payload), $event->message_id)) {
            return;
        }

        if ($takeover->isLikelyAutomaticReply($instance, $phone)) {
            Log::info('WhatsApp bot not paused: outgoing message looks like a WhatsApp Business automatic reply.', [
                'instance' => $instance,
                'phone' => $phone,
            ]);

            return;
        }

        $takeover->pause($instance, $phone);
        if ($privateBeauty) {
            return;
        }

        try {
            $outboundText = $this->extractText($payload);
            $outboundAudio = $outboundText === '' ? $this->audioInfo($payload) : null;

            if ($outboundAudio !== null) {
                // Orçamento falado pelo tatuador: transcreve em segundo plano e detecta o valor.
                $this->dispatchAudioJob($event, $instance, $phone, $outboundAudio, TranscribeWhatsAppAudioJob::OUTBOUND_QUOTE);
            } else {
                $manualQuotes->detectFromOutbound($instance, $phone, $outboundText, $event->message_id);
            }
        } catch (\Throwable $exception) {
            Log::warning('Tattoo manual quote detection failed.', ['instance' => $instance, 'error' => $exception->getMessage()]);
        }

        Log::info('WhatsApp bot paused: business replied manually.', [
            'instance' => $instance,
            'phone' => $phone,
            'minutes' => $takeover->minutes(),
        ]);
    }

    /**
     * Nome público do perfil de quem mandou a mensagem (messages.upsert).
     *
     * @param  array<string, mixed>  $payload
     */
    protected function pushName(array $payload): ?string
    {
        $name = Arr::get($payload, 'data.pushName') ?? Arr::get($payload, 'data.0.pushName') ?? Arr::get($payload, 'pushName');

        return is_string($name) && trim($name) !== '' ? mb_substr(trim($name), 0, 120) : null;
    }

    /** @param  array<string, mixed>  $payload */
    protected function extractPhone(string $remoteJid, array $payload): string
    {
        if (str_ends_with($remoteJid, '@lid')) {
            $alternate = $this->firstString($payload, [
                'data.key.remoteJidAlt',
                'data.0.key.remoteJidAlt',
                'key.remoteJidAlt',
            ]);

            return preg_match('/^(\d+)(?::\d+)?@s\.whatsapp\.net$/D', $alternate ?? '', $parts) ? $parts[1] : '';
        }

        $digits = preg_replace('/\D+/', '', explode('@', $remoteJid)[0]) ?? '';

        return (string) $digits;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function updateCampaignRecipient(EvolutionWebhookEvent $event, array $payload): void
    {
        if (blank($event->message_id)) {
            Log::info('Evolution webhook received without message id.', [
                'event_id' => $event->getKey(),
                'event' => $event->event,
                'instance' => $event->instance,
            ]);

            return;
        }

        $recipient = WhatsAppCampaignRecipient::query()
            ->whereIn('provider_message_id', $this->messageIds($payload))
            ->first();

        if ($recipient === null) {
            Log::info('Evolution webhook message id not matched to campaign recipient.', [
                'event_id' => $event->getKey(),
                'message_id' => $event->message_id,
                'provider_status' => $event->provider_status,
            ]);

            return;
        }

        $status = $this->recipientStatusFromProvider($event->provider_status);

        $recipient->forceFill([
            'status' => $status,
            'sent_at' => $recipient->sent_at ?: now(),
            'provider_status' => $event->provider_status,
            'provider_response' => $payload,
            'error_message' => null,
        ])->save();

        $event->forceFill([
            'processed_at' => now(),
        ])->save();

        $this->campaigns->refreshCounters($recipient->campaign);
    }

    protected function recipientStatusFromProvider(?string $providerStatus): WhatsAppCampaignRecipientStatus
    {
        $status = strtoupper((string) $providerStatus);

        return match ($status) {
            '0' => WhatsAppCampaignRecipientStatus::Failed,
            '1', 'PENDING' => WhatsAppCampaignRecipientStatus::Accepted,
            '2' => WhatsAppCampaignRecipientStatus::Sent,
            '3' => WhatsAppCampaignRecipientStatus::Delivered,
            '4', '5' => WhatsAppCampaignRecipientStatus::Read,
            'READ', 'PLAYED' => WhatsAppCampaignRecipientStatus::Read,
            'DELIVERED', 'DELIVERY_ACK' => WhatsAppCampaignRecipientStatus::Delivered,
            'SENT', 'SERVER_ACK', 'SEND', 'SUCCESS' => WhatsAppCampaignRecipientStatus::Sent,
            'ERROR', 'FAILED', 'FAILURE' => WhatsAppCampaignRecipientStatus::Failed,
            default => WhatsAppCampaignRecipientStatus::Accepted,
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function messageId(array $payload): ?string
    {
        return $this->firstString($payload, [
            'data.key.id',
            'data.0.key.id',
            'data.id',
            'data.0.id',
            'data.messageId',
            'data.0.messageId',
            'data.keyId',
            'data.0.keyId',
            'data.update.0.key.id',
            'data.0.update.0.key.id',
            'data.messages.0.key.id',
            'key.id',
            'messageId',
            'id',
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function providerStatus(array $payload): ?string
    {
        return $this->firstString($payload, [
            'data.status',
            'data.update.status',
            'data.0.status',
            'data.0.update.status',
            'data.update.0.status',
            'data.0.update.0.status',
            'data.message.status',
            'data.key.status',
            'status',
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function remoteJid(array $payload): ?string
    {
        return $this->firstString($payload, [
            'data.key.remoteJid',
            'data.0.key.remoteJid',
            'data.remoteJid',
            'data.0.remoteJid',
            'sender',
        ]);
    }

    /**
     * Evolution can send an update as an array, while the send response is a
     * single object. Keep all known message-id shapes available for matching.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    protected function messageIds(array $payload): array
    {
        $keys = [
            'data.key.id', 'data.0.key.id', 'data.id', 'data.0.id',
            'data.messageId', 'data.0.messageId', 'data.keyId', 'data.0.keyId',
            'data.update.0.key.id', 'data.0.update.0.key.id',
            'data.messages.0.key.id', 'key.id', 'messageId', 'id',
        ];

        return collect($keys)
            ->map(fn (string $key): mixed => Arr::get($payload, $key))
            ->filter(fn (mixed $value): bool => filled($value) && is_scalar($value))
            ->map(fn (mixed $value): string => (string) $value)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $keys
     */
    protected function firstString(array $payload, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = Arr::get($payload, $key);

            if (filled($value) && is_scalar($value)) {
                return (string) $value;
            }
        }

        return null;
    }

    protected function stringValue(mixed $value): ?string
    {
        return filled($value) ? (string) $value : null;
    }
}
