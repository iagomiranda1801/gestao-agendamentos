<?php

namespace App\Services\Beauty;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Models\BeautyAiFlow;
use App\Models\Company;
use App\Models\User;
use App\Services\Company\CompanyModuleService;
use App\Services\Company\CompanyPermissionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BeautyFlowService
{
    public function allows(Company $company, User $user): bool
    {
        return $company->isSalon()
            && app(CompanyModuleService::class)->hasModule($company, CompanyModule::WhatsApp)
            && app(CompanyPermissionService::class)->allows($user, $company, CompanyPermission::ManageSchedulingSettings);
    }

    public function draft(Company $company, User $user): BeautyAiFlow
    {
        abort_unless($this->allows($company, $user), 403);

        $flow = BeautyAiFlow::find($company->id) ?? new BeautyAiFlow([
            'company_id' => $company->id, 'draft' => BeautyFlowDefinition::defaults(), 'revision' => 1,
        ]);
        $flow->draft = BeautyFlowDefinition::withDefaults($flow->draft);

        return $flow;
    }

    public function published(Company $company): array
    {
        $definition = BeautyAiFlow::find($company->id)?->published ?? BeautyFlowDefinition::defaults();

        return BeautyFlowDefinition::withDefaults($definition);
    }

    public function requiresTeamForBooking(Company $company): bool
    {
        return $this->published($company)['booking_mode'] === BeautyFlowDefinition::BOOKING_TEAM;
    }

    public function save(Company $company, User $user, array $definition, int $revision, bool $publish = false): BeautyAiFlow
    {
        abort_unless($this->allows($company, $user), 403);
        $definition = BeautyFlowDefinition::validate($definition, $company);

        return DB::transaction(function () use ($company, $definition, $revision, $publish): BeautyAiFlow {
            Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();
            $flow = BeautyAiFlow::find($company->id) ?? new BeautyAiFlow(['company_id' => $company->id, 'revision' => 1]);
            if ($flow->revision !== $revision) {
                throw ValidationException::withMessages(['data.options' => 'O rascunho mudou. Recarregue a página antes de salvar.']);
            }
            $flow->draft = $definition;
            $flow->revision = $revision + 1;
            if ($publish) {
                $flow->published = $definition;
            }
            $flow->save();

            return $flow;
        });
    }
}
