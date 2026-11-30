<?php

namespace App\Services\Scheduling;

use App\Models\Company;
use App\Models\CompanySchedulingSetting;
use App\Support\PhoneNormalizer;
use App\Support\PublicBookingTextSanitizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CompanySchedulingSettingService
{
    /**
     * @return array<int, string>
     */
    public static function slotIntervalOptions(): array
    {
        return [
            5 => '5 minutos',
            10 => '10 minutos',
            15 => '15 minutos',
            20 => '20 minutos',
            30 => '30 minutos',
            60 => '60 minutos',
            120 => '2 horas',
            180 => '3 horas',
            240 => '4 horas',
            360 => '6 horas',
            480 => '8 horas',
            720 => '12 horas',
            1440 => '1 dia',
        ];
    }

    public static function slotDurationForCalendar(int $minutes): string
    {
        return sprintf('%02d:%02d:00', intdiv($minutes, 60), $minutes % 60);
    }

    public function getOrCreate(Company $company): CompanySchedulingSetting
    {
        $setting = CompanySchedulingSetting::query()
            ->where('company_id', $company->getKey())
            ->first();

        if ($setting) {
            return $setting;
        }

        $setting = new CompanySchedulingSetting([
            'slot_interval_minutes' => 15,
            'calendar_start_time' => '07:00:00',
            'calendar_end_time' => '22:00:00',
            'week_starts_on' => 1,
            'default_calendar_view' => 'timeGridWeek',
            'allow_employee_self_view' => true,
        ]);
        $setting->company()->associate($company);
        $setting->save();

        return $setting->refresh();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Company $company, array $data): CompanySchedulingSetting
    {
        return DB::transaction(function () use ($company, $data): CompanySchedulingSetting {
            $setting = $this->getOrCreate($company);
            if (array_key_exists('ai_provider', $data) && $data['ai_provider'] !== $setting->ai_provider
                && filled($data['ai_provider']) && blank($data['ai_api_key'] ?? null)) {
                throw ValidationException::withMessages(['ai_api_key' => 'Informe uma nova chave ao trocar o provedor de IA.']);
            }
            $payload = $this->preparePayload($data);

            $this->validatePayload(array_merge($setting->getAttributes(), $payload));

            $setting->fill($payload);
            $setting->save();

            return $setting->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function preparePayload(array $data): array
    {
        unset($data['company_id']);

        if (array_key_exists('booking_page_title', $data)) {
            $data['booking_page_title'] = PublicBookingTextSanitizer::bookingPageTitle($data['booking_page_title']);
        }

        if (array_key_exists('booking_page_description', $data)) {
            $data['booking_page_description'] = PublicBookingTextSanitizer::bookingPageDescription($data['booking_page_description']);
        }

        if (array_key_exists('booking_confirmation_message', $data)) {
            $data['booking_confirmation_message'] = PublicBookingTextSanitizer::bookingConfirmationMessage($data['booking_confirmation_message']);
        }

        if (array_key_exists('privacy_notice', $data)) {
            $data['privacy_notice'] = PublicBookingTextSanitizer::privacyNotice($data['privacy_notice']);
        }

        if (array_key_exists('booking_terms', $data)) {
            $data['booking_terms'] = PublicBookingTextSanitizer::bookingTerms($data['booking_terms']);
        }

        if (array_key_exists('whatsapp_instance', $data) && filled($data['whatsapp_instance'])) {
            $data['whatsapp_instance'] = trim((string) $data['whatsapp_instance']);
        }

        if (array_key_exists('tattoo_artist_notify_phone', $data)) {
            $data['tattoo_artist_notify_phone'] = PhoneNormalizer::normalize(
                filled($data['tattoo_artist_notify_phone']) ? (string) $data['tattoo_artist_notify_phone'] : null,
            );
        }

        if (array_key_exists('tattoo_fixed_deposit_amount', $data) && blank($data['tattoo_fixed_deposit_amount'])) {
            $data['tattoo_fixed_deposit_amount'] = null;
        }

        if (array_key_exists('whatsapp_sender_phone', $data)) {
            $data['whatsapp_sender_phone'] = PhoneNormalizer::normalize(
                filled($data['whatsapp_sender_phone']) ? (string) $data['whatsapp_sender_phone'] : null,
            );
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function validatePayload(array $payload): void
    {
        if (($payload['tattoo_ai_enabled'] ?? false) || ($payload['beauty_ai_enabled'] ?? false)) {
            if (blank($payload['ai_provider'] ?? null) || blank($payload['ai_api_key'] ?? null)) {
                throw ValidationException::withMessages(['ai_api_key' => 'Configure provedor e chave próprios antes de ativar a IA.']);
            }
        }
        if (filled($payload['ai_provider'] ?? null)) {
            if (! in_array($payload['ai_provider'], ['gemini', 'openai', 'openrouter'], true)) {
                throw ValidationException::withMessages(['ai_provider' => 'Selecione um provedor de IA válido.']);
            }
            if (blank($payload['ai_api_key'] ?? null)) {
                throw ValidationException::withMessages(['ai_api_key' => 'Informe a chave de API da empresa.']);
            }
            if (blank($payload['ai_model'] ?? null) || ! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:\/-]{0,119}$/', (string) $payload['ai_model'])) {
                throw ValidationException::withMessages(['ai_model' => 'Informe um identificador de modelo válido.']);
            }
        }
        if (blank($payload['ai_provider'] ?? null) && filled($payload['ai_api_key'] ?? null)) {
            throw ValidationException::withMessages(['ai_provider' => 'Selecione o provedor da chave de IA.']);
        }
        if (isset($payload['slot_interval_minutes'])
            && ! array_key_exists((int) $payload['slot_interval_minutes'], self::slotIntervalOptions())) {
            throw ValidationException::withMessages([
                'slot_interval_minutes' => 'Intervalo de horários inválido.',
            ]);
        }

        if (isset($payload['calendar_start_time'], $payload['calendar_end_time'])
            && $payload['calendar_end_time'] <= $payload['calendar_start_time']) {
            throw ValidationException::withMessages([
                'calendar_end_time' => 'O horário final do calendário deve ser posterior ao horário inicial.',
            ]);
        }

        if (isset($payload['maximum_advance_days'])) {
            $days = (int) $payload['maximum_advance_days'];

            if ($days < 1 || $days > 365) {
                throw ValidationException::withMessages([
                    'maximum_advance_days' => 'A quantidade máxima de dias deve estar entre 1 e 365.',
                ]);
            }
        }

        foreach (['minimum_advance_minutes', 'cancellation_minimum_advance_minutes', 'reschedule_minimum_advance_minutes'] as $field) {
            if (isset($payload[$field]) && (int) $payload[$field] < 0) {
                throw ValidationException::withMessages([
                    $field => 'O valor não pode ser negativo.',
                ]);
            }
        }

        if (array_key_exists('booking_primary_color', $payload)
            && filled($payload['booking_primary_color'])
            && ! preg_match('/^#[0-9A-Fa-f]{6}$/', (string) $payload['booking_primary_color'])) {
            throw ValidationException::withMessages([
                'booking_primary_color' => 'Informe uma cor hexadecimal válida.',
            ]);
        }

        if ((bool) ($payload['whatsapp_notifications_enabled'] ?? false)) {
            if (blank($payload['whatsapp_instance'] ?? null) && blank(config('services.evolution.instance'))) {
                throw ValidationException::withMessages([
                    'whatsapp_instance' => 'Informe a instância Evolution desta empresa ou configure EVOLUTION_INSTANCE no servidor.',
                ]);
            }

            if (blank($payload['whatsapp_sender_phone'] ?? null)) {
                throw ValidationException::withMessages([
                    'whatsapp_sender_phone' => 'Informe o número WhatsApp remetente da empresa.',
                ]);
            }
        }

        if (array_key_exists('retention_min_days', $payload) && $payload['retention_min_days'] !== null && $payload['retention_min_days'] !== '') {
            $days = (int) $payload['retention_min_days'];

            if ($days < 7 || $days > 365) {
                throw ValidationException::withMessages([
                    'retention_min_days' => 'O mínimo de dias para cliente sumido deve estar entre 7 e 365.',
                ]);
            }
        }
    }
}
