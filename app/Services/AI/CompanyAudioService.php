<?php

namespace App\Services\AI;

use App\Enums\CompanyModule;
use App\Models\AudioUsage;
use App\Models\Company;
use App\Models\User;
use App\Services\Company\CompanyModuleService;
use App\Services\WhatsApp\Audio\AudioTranscription;
use App\Support\CompanyDateTime;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class CompanyAudioService
{
    public function __construct(
        private CompanyModuleService $modules,
        private OpenRouterAudioTranscriber $transcriber,
    ) {}

    public function enabled(Company $company, string $channel): bool
    {
        if (! config('services.whatsapp_audio.enabled') || ! $this->modules->isAccessAllowed($company)
            || ! $this->modules->hasModule($company, CompanyModule::AudioTranscription)) {
            return false;
        }

        return match ($channel) {
            AudioUsage::WHATSAPP => $company->audio_whatsapp && $this->modules->hasModule($company, CompanyModule::WhatsApp),
            AudioUsage::ASSISTANT => $company->audio_assistant && $this->modules->hasModule($company, CompanyModule::AiAssistant),
            default => false,
        };
    }

    public function maxSeconds(Company $company): int
    {
        return min((int) $company->audio_max_seconds, (int) config('services.whatsapp_audio.max_seconds', 180));
    }

    public function hasKey(Company $company): bool
    {
        return $this->key($company) !== null;
    }

    private function key(Company $company): ?string
    {
        if ($company->audio_key_source === 'platform') {
            return filled(config('services.openrouter.api_key')) ? config('services.openrouter.api_key') : null;
        }
        if ($company->audio_key_source !== 'company') {
            return null;
        }

        if (filled($company->audio_api_key)) {
            return $company->audio_api_key;
        }
        $setting = $company->schedulingSetting()->where('ai_provider', 'openrouter')->first();

        return filled($setting?->ai_api_key) ? $setting->ai_api_key : null;
    }

    public function transcribe(Company $company, string $channel, string $requestId, string $binary, string $format, int $seconds): AudioTranscription
    {
        if ($seconds < 1 || $binary === '' || $requestId === '') {
            return AudioTranscription::failure(AudioTranscription::FAILED);
        }
        if (strlen($binary) > (int) config('services.whatsapp_audio.max_bytes')) {
            return AudioTranscription::failure(AudioTranscription::TOO_LONG, $seconds);
        }

        // Serialize reservations per tenant. Never hold a database lock during the HTTP call.
        $reservation = DB::transaction(function () use ($company, $channel, $requestId, $seconds) {
            $tenant = Company::query()->lockForUpdate()->find($company->id);
            if (! $tenant || ! $this->enabled($tenant, $channel)) {
                return AudioTranscription::failure(AudioTranscription::DISABLED, $seconds);
            }
            if ($seconds > $this->maxSeconds($tenant)) {
                return AudioTranscription::failure(AudioTranscription::TOO_LONG, $seconds);
            }

            $key = $this->key($tenant);
            if ($key === null) {
                return AudioTranscription::failure(AudioTranscription::UNAVAILABLE, $seconds);
            }

            $hash = hash('sha256', $channel.':'.$requestId);
            $usage = AudioUsage::query()->where('company_id', $tenant->id);
            if ((clone $usage)->where('request_hash', $hash)->exists()) {
                return AudioTranscription::failure(AudioTranscription::DUPLICATE, $seconds);
            }

            $now = CompanyDateTime::nowLocal($tenant);
            $month = $usage->whereBetween('local_date', [$now->startOfMonth()->toDateString(), $now->endOfMonth()->toDateString()]);
            (clone $month)->where('status', 'pending')->where('created_at', '<', now()->subMinutes(10))->update(['status' => 'unknown']);
            $used = (int) $month->whereIn('status', ['pending', 'ok'])->sum('seconds');
            if ($used + $seconds > $tenant->audio_monthly_minutes * 60) {
                return AudioTranscription::failure(AudioTranscription::LIMIT, $seconds);
            }

            $entry = AudioUsage::create([
                'company_id' => $tenant->id, 'request_hash' => $hash, 'channel' => $channel,
                'key_source' => $tenant->audio_key_source,
                'model' => $tenant->audio_model ?: config('services.openrouter.audio_model'),
                'local_date' => $now->toDateString(), 'seconds' => $seconds, 'status' => 'pending',
            ]);

            return [$entry, $key];
        }, 3);

        if ($reservation instanceof AudioTranscription) {
            return $reservation;
        }

        [$entry, $key] = $reservation;
        try {
            $result = $this->transcriber->transcribe($binary, $format, $key, [
                'company_id' => $company->id, 'usage_id' => $entry->id, 'channel' => $channel,
            ], $entry->model);
        } catch (Throwable $exception) {
            $entry->update(['status' => 'failed']);
            Log::warning('Audio provider failed', ['usage_id' => $entry->id, 'type' => $exception::class]);

            return AudioTranscription::failure(AudioTranscription::FAILED, $seconds);
        }

        $ok = filled($result['text']);
        $alert = DB::transaction(function () use ($entry, $result, $ok) {
            $tenant = Company::query()->lockForUpdate()->findOrFail($entry->company_id);
            $entry->update([
                'status' => $ok ? 'ok' : 'inaudible',
                'input_tokens' => $result['input_tokens'], 'output_tokens' => $result['output_tokens'],
                'cost_usd' => $result['cost_usd'] ?? null,
            ]);
            if (! $ok || ! $tenant->audio_alerts) {
                return null;
            }

            $date = CarbonImmutable::parse($entry->local_date);
            $used = (int) AudioUsage::where('company_id', $tenant->id)->where('status', 'ok')
                ->whereBetween('local_date', [$date->startOfMonth()->toDateString(), $date->endOfMonth()->toDateString()])->sum('seconds');
            $limit = $tenant->audio_monthly_minutes * 60;
            foreach ([100, 80] as $percent) {
                $threshold = $limit * $percent / 100;
                if ($used >= $threshold && $used - $entry->seconds < $threshold) {
                    return [$tenant, $percent];
                }
            }

            return null;
        }, 3);

        if ($alert) {
            $this->notify(...$alert);
        }

        return $ok
            ? AudioTranscription::ok($result['text'], $entry->model, $result['input_tokens'], $result['output_tokens'], $seconds)
            : AudioTranscription::failure(AudioTranscription::FAILED, $seconds);
    }

    private function notify(Company $tenant, int $percent): void
    {
        try {
            $recipients = User::where('is_super_admin', true)->where('is_active', true)->get()
                ->merge($tenant->activeAdmins()->get());
            if ($recipients->isNotEmpty()) {
                Notification::make()->warning()->title("{$tenant->name} atingiu {$percent}% da franquia de áudio")
                    ->body($percent === 100
                        ? 'Novas transcrições estão pausadas. A franquia será renovada no primeiro dia do mês. O atendimento por texto continua disponível.'
                        : 'Acompanhe o consumo de áudio deste mês para evitar a interrupção das transcrições.')
                    ->sendToDatabase($recipients);
            }
        } catch (Throwable $exception) {
            Log::warning('Audio usage notification failed', ['company_id' => $tenant->id, 'type' => $exception::class]);
        }
    }
}
