<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ReviewAudioAccessCommand extends Command
{
    protected $signature = 'audio:review-access';

    protected $description = 'Lista empresas com transcrições anteriores ou acesso atual, sem exibir chaves nem mensagens.';

    public function handle(): int
    {
        $hasUsage = Schema::hasTable('audio_usages');
        $historical = DB::table('tattoo_ai_messages')->where('source', 'audio')
            ->selectRaw('company_id, MAX(created_at) as latest')->groupBy('company_id')->pluck('latest', 'company_id');
        $recent = $hasUsage ? DB::table('audio_usages')->where('status', 'ok')
            ->selectRaw('company_id, MAX(created_at) as latest')->groupBy('company_id')->pluck('latest', 'company_id') : collect();

        $rows = [];
        foreach (DB::table('companies')->orderBy('id')->cursor() as $company) {
            $modules = json_decode($company->enabled_modules ?? '[]', true);
            $enabled = in_array('audio_transcription', $modules ?: [], true);
            $last = max($historical->get($company->id), $recent->get($company->id));
            if (! $enabled && ! $last) {
                continue;
            }

            $rows[] = [$company->id, $company->name, $last ?: '—', $enabled ? 'Sim' : 'Não',
                $enabled ? ($company->audio_key_source === 'platform' ? 'Plataforma' : 'Empresa') : '—'];
        }
        $this->table(['ID', 'Empresa', 'Última transcrição registrada', 'Liberado', 'Créditos'], $rows);
        $this->info('Os bots sem histórico anterior podem não aparecer. Confira os atendimentos ativos antes da implantação.');

        return self::SUCCESS;
    }
}
