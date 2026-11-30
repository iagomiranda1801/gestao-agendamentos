<?php

namespace App\Console\Commands;

use App\Enums\CompanyPermission;
use App\Models\Company;
use App\Models\User;
use App\Services\Company\CompanyPermissionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillCompanyAccessCommand extends Command
{
    protected $signature = 'access:backfill
                            {--dry-run : Listar alterações sem gravar (padrão)}
                            {--apply : Gravar o snapshot efetivo e access_version 3}';

    protected $description = 'Atualiza memberships antigos para o catálogo v3, preservando o acesso efetivo atual';

    public function handle(CompanyPermissionService $access): int
    {
        $apply = (bool) $this->option('apply');

        if ($apply && $this->option('dry-run')) {
            $this->warn('A opção --apply prevalece sobre --dry-run.');
        }

        $pending = 0;
        $updated = 0;

        $rows = DB::table('company_user')
            ->where('access_version', '<', CompanyPermission::ACCESS_VERSION)
            ->orderBy('company_id')
            ->orderBy('user_id')
            ->get();

        foreach ($rows as $row) {
            $company = Company::query()->find($row->company_id);
            $user = User::query()->find($row->user_id);
            if ($company === null || $user === null) {
                continue;
            }

            $pending++;
            $roleValue = (string) $row->role;
            $snapshot = $access->configuredPermissions($user, $company);

            $this->line(sprintf(
                'company=%d user=%d role=%s version=%d -> %d perms=%d',
                $company->getKey(),
                $user->getKey(),
                $roleValue,
                (int) $row->access_version,
                CompanyPermission::ACCESS_VERSION,
                count($snapshot)
            ));

            if (! $apply) {
                continue;
            }

            $company->users()->updateExistingPivot($user->getKey(), [
                'permissions' => $snapshot,
                'access_version' => CompanyPermission::ACCESS_VERSION,
            ]);
            $updated++;
        }

        if ($apply) {
            $this->info("Memberships atualizados: {$updated} de {$pending} pendentes.");
        } else {
            $this->info("Simulação: {$pending} memberships pendentes. Rode com --apply para gravar (não faz isso no deploy automaticamente).");
        }

        return self::SUCCESS;
    }
}
