<?php

namespace App\Services\Clients;

use App\Enums\AppointmentStatus;
use App\Enums\ClientRetentionBand;
use App\Enums\WhatsAppAutomationSendStatus;
use App\Enums\WhatsAppAutomationType;
use App\Models\Attendance;
use App\Models\Client;
use App\Models\Company;
use App\Models\CompanySchedulingSetting;
use App\Models\WhatsAppAutomationSend;
use App\Services\Scheduling\CompanySchedulingSettingService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Calcula o ritmo de visitas de cada cliente e quem está sumido.
 *
 * Ritmo = média de dias entre atendimentos concluídos, com mínimo configurável (padrão 20).
 * Retorno esperado = última visita + ritmo.
 */
class ClientRetentionService
{
    public const DEFAULT_MIN_DAYS = 20;

    public const LOST_AFTER_DAYS = 90;

    public const CACHE_SECONDS = 300;

    public function minDays(Company $company): int
    {
        $value = CompanySchedulingSetting::query()
            ->where('company_id', $company->getKey())
            ->value('retention_min_days');

        return max(1, (int) ($value ?: self::DEFAULT_MIN_DAYS));
    }

    public function setMinDays(Company $company, int $days): void
    {
        $days = min(365, max(7, $days));

        $setting = app(CompanySchedulingSettingService::class)->getOrCreate($company);
        $setting->retention_min_days = $days;
        $setting->save();

        $this->forget($company);
    }

    public function forget(Company $company): void
    {
        Cache::forget($this->cacheKey($company));
    }

    /**
     * Clientes sumidos, ordenados por prioridade (valor x atraso).
     *
     * @return Collection<int, ClientRetentionRow>
     */
    public function lapsed(Company $company): Collection
    {
        return collect(Cache::remember(
            $this->cacheKey($company),
            self::CACHE_SECONDS,
            fn (): array => $this->compute($company)
                ->map(fn (ClientRetentionRow $row): array => $row->toArray())
                ->all(),
        ))->map(fn (array $row): ClientRetentionRow => ClientRetentionRow::fromArray($row));
    }

    /**
     * @return Collection<int, ClientRetentionRow>
     */
    public function lapsedInBand(Company $company, ?ClientRetentionBand $band): Collection
    {
        $rows = $this->lapsed($company);

        return $band === null ? $rows : $rows->filter(fn (ClientRetentionRow $row): bool => $row->band === $band)->values();
    }

    /**
     * @return list<int>
     */
    public function lapsedClientIds(Company $company, ?ClientRetentionBand $band = null): array
    {
        return $this->lapsedInBand($company, $band)->map(fn (ClientRetentionRow $row): int => $row->clientId)->values()->all();
    }

    public function row(Company $company, int $clientId): ?ClientRetentionRow
    {
        return $this->lapsed($company)->first(fn (ClientRetentionRow $row): bool => $row->clientId === $clientId);
    }

    /**
     * @return array{total: int, bands: array<string, int>, monthly_revenue_at_risk: float, win_back_sent: int, win_back_returned: int}
     */
    public function summary(Company $company): array
    {
        $rows = $this->lapsed($company);
        $bands = [];

        foreach (ClientRetentionBand::cases() as $band) {
            $bands[$band->value] = $rows->filter(fn (ClientRetentionRow $row): bool => $row->band === $band)->count();
        }

        [$sent, $returned] = $this->winBackResults($company);

        return [
            'total' => $rows->count(),
            'bands' => $bands,
            'monthly_revenue_at_risk' => round($rows->sum(fn (ClientRetentionRow $row): float => $row->monthlyValue), 2),
            'win_back_sent' => $sent,
            'win_back_returned' => $returned,
        ];
    }

    /**
     * Reconquistas enviadas nos últimos 90 dias e quantos clientes voltaram depois.
     *
     * @return array{0: int, 1: int}
     */
    public function winBackResults(Company $company, int $days = 90): array
    {
        $since = now()->subDays($days);

        $sends = WhatsAppAutomationSend::query()
            ->where('company_id', $company->getKey())
            ->where('type', WhatsAppAutomationType::WinBack->value)
            ->where('status', WhatsAppAutomationSendStatus::Sent->value)
            ->whereNotNull('sent_at')
            ->where('sent_at', '>=', $since)
            ->select('client_id', DB::raw('MIN(sent_at) as first_sent_at'))
            ->groupBy('client_id')
            ->get();

        if ($sends->isEmpty()) {
            return [0, 0];
        }

        $returned = 0;

        foreach ($sends->chunk(500) as $chunk) {
            $lastVisits = Attendance::query()
                ->where('company_id', $company->getKey())
                ->whereIn('client_id', $chunk->pluck('client_id'))
                ->whereNotNull('completed_at')
                ->select('client_id', DB::raw('MAX(completed_at) as last_at'))
                ->groupBy('client_id')
                ->pluck('last_at', 'client_id');

            foreach ($chunk as $send) {
                $last = $lastVisits[$send->client_id] ?? null;

                if ($last !== null && CarbonImmutable::parse($last)->greaterThan(CarbonImmutable::parse($send->first_sent_at))) {
                    $returned++;
                }
            }
        }

        return [$sends->count(), $returned];
    }

    /**
     * @return Collection<int, ClientRetentionRow>
     */
    protected function compute(Company $company): Collection
    {
        $minDays = $this->minDays($company);
        $now = CarbonImmutable::now();
        $cutoff = $now->subDays($minDays);

        $stats = Attendance::query()
            ->join('clients', 'clients.id', '=', 'attendances.client_id')
            ->where('attendances.company_id', $company->getKey())
            ->where('clients.company_id', $company->getKey())
            ->where('clients.is_active', true)
            ->whereNotNull('attendances.completed_at')
            ->whereNotExists(function ($query) use ($now): void {
                $query->selectRaw('1')
                    ->from('appointments')
                    ->whereColumn('appointments.client_id', 'clients.id')
                    ->whereIn('appointments.status', [
                        AppointmentStatus::Pending->value,
                        AppointmentStatus::Confirmed->value,
                        AppointmentStatus::InProgress->value,
                    ])
                    ->where('appointments.start_at', '>', $now);
            })
            ->groupBy('attendances.client_id')
            ->havingRaw('MAX(attendances.completed_at) < ?', [$cutoff->toDateTimeString()])
            ->select([
                'attendances.client_id',
                DB::raw('COUNT(*) as visits'),
                DB::raw('MIN(attendances.completed_at) as first_at'),
                DB::raw('MAX(attendances.completed_at) as last_at'),
                DB::raw('COALESCE(SUM(attendances.final_amount), 0) as total_spent'),
            ])
            ->get();

        if ($stats->isEmpty()) {
            return collect();
        }

        $clientIds = $stats->pluck('client_id')->all();

        $clients = Client::query()
            ->whereIn('id', $clientIds)
            ->get(['id', 'name', 'phone', 'phone_normalized', 'whatsapp_marketing_opt_in'])
            ->keyBy('id');

        $lastServices = [];

        foreach (array_chunk($clientIds, 500) as $chunk) {
            Attendance::query()
                ->where('company_id', $company->getKey())
                ->whereIn('client_id', $chunk)
                ->whereNotNull('completed_at')
                ->orderByDesc('completed_at')
                ->orderByDesc('id')
                ->get(['client_id', 'service_name_snapshot'])
                ->each(function (Attendance $attendance) use (&$lastServices): void {
                    $lastServices[$attendance->client_id] ??= $attendance->service_name_snapshot;
                });
        }

        return $stats
            ->map(function ($stat) use ($clients, $lastServices, $minDays, $now): ?ClientRetentionRow {
                $client = $clients->get($stat->client_id);

                if ($client === null) {
                    return null;
                }

                $visits = (int) $stat->visits;
                $first = CarbonImmutable::parse($stat->first_at);
                $last = CarbonImmutable::parse($stat->last_at);
                $daysSince = (int) floor($last->diffInDays($now, true));

                $average = $visits > 1 ? $first->diffInDays($last, true) / ($visits - 1) : null;
                $rhythm = (int) max($minDays, (int) round($average ?? $minDays));

                $band = self::bandFor($daysSince, $rhythm);

                if ($band === null) {
                    return null;
                }

                $totalSpent = (float) $stat->total_spent;
                $avgTicket = $visits > 0 ? $totalSpent / $visits : 0.0;
                $monthlyValue = $avgTicket * (30 / $rhythm);
                $overdueDays = $daysSince - $rhythm;

                return new ClientRetentionRow(
                    clientId: (int) $client->id,
                    name: (string) $client->name,
                    phone: $client->phone_normalized ?: $client->phone,
                    marketingOptIn: (bool) $client->whatsapp_marketing_opt_in,
                    lastService: $lastServices[$client->id] ?? null,
                    lastVisitAt: $last->toIso8601String(),
                    daysSince: $daysSince,
                    rhythmDays: $rhythm,
                    visits: $visits,
                    totalSpent: round($totalSpent, 2),
                    averageTicket: round($avgTicket, 2),
                    monthlyValue: round($monthlyValue, 2),
                    overdueDays: $overdueDays,
                    band: $band,
                    priority: round($totalSpent * max(1, $overdueDays), 4),
                );
            })
            ->filter()
            ->sortByDesc(fn (ClientRetentionRow $row): float => $row->priority)
            ->values();
    }

    public static function bandFor(int $daysSince, int $rhythm): ?ClientRetentionBand
    {
        if ($daysSince > self::LOST_AFTER_DAYS) {
            return ClientRetentionBand::Lost;
        }

        if ($daysSince >= 2 * $rhythm) {
            return ClientRetentionBand::AtRisk;
        }

        if ($daysSince > $rhythm) {
            return ClientRetentionBand::Late;
        }

        return null;
    }

    public function suggestedMessage(ClientRetentionRow $row, Company $company): string
    {
        $firstName = trim(explode(' ', trim($row->name))[0] ?? '') ?: $row->name;
        $service = $row->lastService ? 'da sua '.mb_strtolower($row->lastService) : 'da sua última visita';

        return "Oi {$firstName}, já faz {$row->daysSince} dias {$service} aqui na {$company->name}. Bora renovar? É só responder que a gente marca seu horário 😊";
    }

    public function whatsappUrl(ClientRetentionRow $row, Company $company): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $row->phone) ?? '';

        if ($digits === '') {
            return null;
        }

        if (strlen($digits) <= 11) {
            $digits = '55'.$digits;
        }

        return 'https://wa.me/'.$digits.'?text='.rawurlencode($this->suggestedMessage($row, $company));
    }

    protected function cacheKey(Company $company): string
    {
        // Version the scalar payload so legacy serialized objects are never read.
        return 'client-retention:v2:'.$company->getKey();
    }
}
