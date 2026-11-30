<?php

namespace App\Policies;

use App\Enums\CompanyPermission;
use App\Models\ScheduleBlock;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyRecords;
use App\Policies\Concerns\AuthorizesSchedulingAccess;
use App\Services\Company\CompanyPermissionService;

class ScheduleBlockPolicy
{
    use AuthorizesCompanyRecords;
    use AuthorizesSchedulingAccess;

    public function viewAny(User $user): bool
    {
        return $this->schedulingPermission($user, null, CompanyPermission::ManageScheduleBlocks);
    }

    public function view(User $user, ScheduleBlock $block): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $block->company)
            && $this->schedulingPermission($user, $block->company, CompanyPermission::ManageScheduleBlocks) && app(CompanyPermissionService::class)->canAccessProfessional($user, $block->company, $block->professional_id === null ? null : (int) $block->professional_id);
    }

    public function create(User $user): bool
    {
        return $this->schedulingPermission($user, null, CompanyPermission::ManageScheduleBlocks);
    }

    public function update(User $user, ScheduleBlock $block): bool
    {
        return $this->view($user, $block);
    }

    public function delete(User $user, ScheduleBlock $block): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
