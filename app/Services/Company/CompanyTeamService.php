<?php

namespace App\Services\Company;

use App\Enums\AdminAuditAction;
use App\Enums\CompanyPermission;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\Professional;
use App\Models\User;
use App\Services\Admin\AdminAuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class CompanyTeamService
{
    public function __construct(protected CompanyMembershipGuard $membershipGuard) {}

    /** @param array<string, mixed> $data */
    public function create(Company $company, array $data): User
    {
        $actor = $this->authorizeManager($company);
        $this->validateData($company, $data);
        if (User::query()->where('email', $data['email'])->exists()) {
            throw ValidationException::withMessages(['email' => 'Este e-mail já possui uma conta. Solicite ao administrador da plataforma o vínculo seguro.']);
        }

        return DB::transaction(function () use ($company, $data, $actor): User {
            Company::query()->whereKey($company)->lockForUpdate()->firstOrFail();
            $this->authorizeManager($company);
            $user = User::query()->create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
                'is_active' => true,
                'is_super_admin' => false,
            ]);
            $company->users()->attach($user, [
                'role' => CompanyRole::from($data['role'])->value,
                'is_active' => (bool) ($data['membership_active'] ?? true),
                'permissions' => $this->permissionsPayload($company, CompanyRole::from($data['role']), $data),
                'access_version' => CompanyPermission::ACCESS_VERSION,
                'agenda_scope' => $this->scopePayload(CompanyRole::from($data['role']), $data),
            ]);
            $this->linkProfessional($company, $user, $data);
            $this->audit($actor, $company, $user, [], AdminAuditAction::CompanyMembershipAttached);

            return $user->refresh();
        });
    }

    /** @param array<string, mixed> $data */
    public function update(Company $company, User $user, array $data): User
    {
        $actor = $this->authorizeManager($company);
        $this->validateData($company, $data, $user);
        $membership = $company->users()->where('users.id', $user->getKey())->first()?->pivot;
        abort_unless($membership !== null, 404);
        $role = CompanyRole::from($data['role']);
        $active = (bool) ($data['membership_active'] ?? true);

        $emailTaken = User::query()->where('email', $data['email'])->whereKeyNot($user->getKey())->exists();
        if ($emailTaken) {
            throw ValidationException::withMessages(['email' => 'Este e-mail já está em uso.']);
        }

        return DB::transaction(function () use ($company, $user, $data, $role, $active, $actor): User {
            Company::query()->whereKey($company)->lockForUpdate()->firstOrFail();
            $this->authorizeManager($company);
            if ($this->membershipGuard->wouldRemoveLastActiveAdmin($company, $user, $role, $active)) {
                throw ValidationException::withMessages(['role' => 'Não é possível remover ou desativar o último administrador ativo da empresa.']);
            }
            $before = $this->snapshot($company, $user);
            $payload = ['name' => $data['name'], 'email' => $data['email']];
            if (filled($data['password'] ?? null)) {
                $payload['password'] = $data['password'];
            }
            // The identity may be shared by several companies; only its owner can edit it there.
            if ($user->companies()->count() > 1 && ! $actor->is($user)) {
                if ($user->name !== $payload['name'] || $user->email !== $payload['email'] || isset($payload['password'])) {
                    throw ValidationException::withMessages(['email' => 'Esta conta pertence a várias empresas. Somente o titular pode alterar seus dados de identificação e senha.']);
                }
            } else {
                $user->update($payload);
            }
            $company->users()->updateExistingPivot($user->getKey(), [
                'role' => $role->value,
                'is_active' => $active,
                'permissions' => $this->permissionsPayload($company, $role, $data),
                'access_version' => CompanyPermission::ACCESS_VERSION,
                'agenda_scope' => $this->scopePayload($role, $data),
            ]);
            $this->linkProfessional($company, $user, $data);
            $this->audit($actor, $company, $user, $before, AdminAuditAction::CompanyMembershipUpdated);

            return $user->refresh();
        });
    }

    /** @param array<string, mixed> $data @return list<string> */
    protected function permissionsPayload(Company $company, CompanyRole $role, array $data): array
    {
        if ($data['use_role_defaults'] ?? true) {
            return app(CompanyPermissionService::class)->profilePermissions($role, $company);
        }

        $permissions = array_values(array_unique($data['permissions'] ?? []));
        $available = array_keys(CompanyPermission::availableOptions($company));
        if (array_diff($permissions, $available) !== []) {
            throw ValidationException::withMessages(['permissions' => 'Há permissões inválidas ou de módulos indisponíveis.']);
        }
        $agendaActions = [CompanyPermission::CreateAppointments, CompanyPermission::EditAppointments, CompanyPermission::CancelAppointments,
            CompanyPermission::StartAppointments, CompanyPermission::CompleteAppointments, CompanyPermission::ManageScheduleBlocks];
        if (array_intersect($permissions, array_map(fn (CompanyPermission $permission): string => $permission->value, $agendaActions)) !== []) {
            $permissions[] = CompanyPermission::ViewAppointments->value;
        }
        if (in_array(CompanyPermission::ExportFinancialReports->value, $permissions, true)) {
            $permissions[] = CompanyPermission::ViewFinancialReports->value;
        }
        if ($role !== CompanyRole::CompanyAdmin) {
            $permissions = array_values(array_diff($permissions, [CompanyPermission::ManagePermissions->value]));
        }

        if ($role === CompanyRole::CompanyAdmin && ! in_array(CompanyPermission::ManagePermissions->value, $permissions, true)) {
            $permissions[] = CompanyPermission::ManagePermissions->value;
        }

        return array_values(array_unique($permissions));
    }

    protected function authorizeManager(Company $company): User
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User && app(CompanyPermissionService::class)->allows($actor, $company, CompanyPermission::ManagePermissions), 403);

        return $actor;
    }

    protected function validateData(Company $company, array $data, ?User $user = null): void
    {
        validator($data, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => [$user === null ? 'required' : 'nullable', 'string', Password::defaults()],
            'role' => ['required', Rule::enum(CompanyRole::class)],
            'membership_active' => ['sometimes', 'boolean'],
            'use_role_defaults' => ['sometimes', 'boolean'],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', Rule::in(array_keys(CompanyPermission::availableOptions($company)))],
            'agenda_scope' => ['sometimes', Rule::in(['own', 'all'])],
            'professional_id' => ['nullable', 'integer', Rule::exists('professionals', 'id')->where('company_id', $company->getKey())->where('is_active', true)],
        ])->validate();
    }

    protected function scopePayload(CompanyRole $role, array $data): string
    {
        return $data['agenda_scope'] ?? (in_array($role, [CompanyRole::CompanyAdmin, CompanyRole::Manager, CompanyRole::Receptionist], true) ? 'all' : 'own');
    }

    protected function linkProfessional(Company $company, User $user, array $data): void
    {
        if (! array_key_exists('professional_id', $data)) {
            return;
        }
        $professional = filled($data['professional_id'])
            ? Professional::query()->where('company_id', $company->getKey())->whereKey($data['professional_id'])->lockForUpdate()->firstOrFail()
            : null;
        if ($professional?->user_id !== null && (int) $professional->user_id !== (int) $user->getKey()) {
            throw ValidationException::withMessages(['professional_id' => 'Este profissional já possui outro usuário vinculado.']);
        }
        Professional::query()->where('company_id', $company->getKey())->where('user_id', $user->getKey())->update(['user_id' => null]);
        $professional?->update(['user_id' => $user->getKey()]);
    }

    protected function snapshot(Company $company, User $user): array
    {
        $snapshot = app(AdminAuditService::class)->membershipSnapshot($company, $user);
        $pivot = $company->users()->whereKey($user->getKey())->first()?->pivot;

        return [...$snapshot, 'agenda_scope' => $pivot?->agenda_scope, 'access_version' => $pivot?->access_version,
            'professional_id' => app(CompanyPermissionService::class)->professionalId($user, $company)];
    }

    protected function audit(User $actor, Company $company, User $user, array $before, AdminAuditAction $action): void
    {
        app(AdminAuditService::class)->record($actor, $action, $user, $before, $this->snapshot($company, $user), $company,
            metadata: ['origin' => 'company_panel']);
    }
}
