<?php

namespace App\Filament\Admin\Pages;

use App\Enums\CompanyModule;
use App\Filament\Admin\Resources\Companies\CompanyResource;
use App\Models\AudioUsage;
use App\Models\Company;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class AIUsagePage extends Page
{
    protected static ?string $title = 'Consumo de IA';

    protected static ?string $slug = 'operacao/consumo-ia';

    protected static string|UnitEnum|null $navigationGroup = 'Operação';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected string $view = 'filament.admin.pages.ai-usage';

    public string $month = '';

    public string $company = '';

    public string $channel = '';

    public string $model = '';

    public string $keySource = '';

    public static function canAccess(): bool
    {
        return auth()->user()?->isPlatformAdmin() === true;
    }

    public function mount(): void
    {
        $this->resetFilters();
    }

    public function resetFilters(): void
    {
        $this->month = now('America/Sao_Paulo')->format('Y-m');
        $this->reset('company', 'channel', 'model', 'keySource');
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);
        $month = preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $this->month)
            ? CarbonImmutable::parse($this->month.'-01') : CarbonImmutable::now('America/Sao_Paulo');
        $base = AudioUsage::query()->whereBetween('local_date', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()])
            ->when($this->company !== '', fn ($query) => $query->where('company_id', (int) $this->company));
        $totals = (clone $base)->where('status', 'ok')->groupBy('company_id')
            ->selectRaw('company_id, SUM(seconds) as used_seconds')->pluck('used_seconds', 'company_id');
        $rows = (clone $base)
            ->when($this->channel !== '', fn ($query) => $query->where('channel', $this->channel))
            ->when($this->model !== '', fn ($query) => $query->where('model', $this->model))
            ->when($this->keySource !== '', fn ($query) => $query->where('key_source', $this->keySource))
            ->groupBy('company_id')
            ->selectRaw("company_id,
                SUM(CASE WHEN status = 'ok' THEN 1 ELSE 0 END) AS completed,
                SUM(CASE WHEN status = 'ok' THEN seconds ELSE 0 END) AS duration,
                SUM(CASE WHEN status IN ('failed','inaudible','unknown') THEN 1 ELSE 0 END) AS failures,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_count,
                SUM(CASE WHEN cost_usd IS NULL AND status != 'pending' THEN 1 ELSE 0 END) AS missing_cost,
                SUM(cost_usd) AS cost")
            ->get()->keyBy('company_id');
        $companies = Company::query()->orderBy('name')->get(['id', 'name', 'slug', 'audio_monthly_minutes', 'enabled_modules']);
        $results = $companies->filter(fn (Company $company) => $rows->has($company->id)
            || (($this->company === '' || (int) $this->company === $company->id)
                && in_array(CompanyModule::AudioTranscription->value, $company->enabled_modules ?? [], true)))
            ->map(function (Company $company) use ($rows, $totals): array {
                $used = (int) ($totals[$company->id] ?? 0);

                return [
                    'name' => $company->name,
                    'url' => CompanyResource::getUrl('edit', ['record' => $company]),
                    'row' => $rows->get($company->id),
                    'minutes' => $company->audio_monthly_minutes,
                    'percent' => (int) floor(100 * $used / max(1, $company->audio_monthly_minutes * 60)),
                ];
            })->sortByDesc('percent');
        $models = AudioUsage::query()->distinct()->orderBy('model')->pluck('model', 'model');
        $channels = AudioUsage::CHANNELS;

        return compact('rows', 'companies', 'results', 'models', 'channels');
    }
}
