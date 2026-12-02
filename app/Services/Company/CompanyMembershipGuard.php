<?php

namespace App\Services\Company;

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class CompanyMembershipGuard
{
    public const LAST_ACTIVE_ADMIN_MESSAGE = 'Não é possível remover ou desativar o último administrador ativo da empresa.';

    public function ensureCanUpdate(Company $company, User $user, CompanyRole $role, bool $isActive): void
    {
        if ($role === CompanyRole::CompanyAdmin && $isActive) {
            return;
        }

        if ($this->wouldDetachLastActiveAdmin($company, [$user->getKey()])) {
            throw ValidationException::withMessages(['role' => self::LAST_ACTIVE_ADMIN_MESSAGE]);
        }
    }

    /** @param list<int> $userIds */
    public function ensureCanDetach(Company $company, array $userIds): void
    {
        if ($this->wouldDetachLastActiveAdmin($company, $userIds)) {
            throw new \InvalidArgumentException(self::LAST_ACTIVE_ADMIN_MESSAGE);
        }
    }

    /** @param list<int> $userIds */
    protected function wouldDetachLastActiveAdmin(Company $company, array $userIds): bool
    {
        $adminIds = $company->activeAdmins()->lockForUpdate()->pluck('users.id')->all();

        return $adminIds !== [] && array_diff($adminIds, $userIds) === [];
    }
}
