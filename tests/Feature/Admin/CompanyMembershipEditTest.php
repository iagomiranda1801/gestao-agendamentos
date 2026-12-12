<?php

namespace Tests\Feature\Admin;

use App\Enums\AdminAuditAction;
use App\Enums\CompanyPermission;
use App\Enums\CompanyRole;
use App\Filament\Admin\Resources\Companies\Pages\EditCompany;
use App\Filament\Admin\Resources\Companies\RelationManagers\UsersRelationManager;
use App\Filament\Admin\Resources\Users\Pages\EditUser;
use App\Filament\Admin\Resources\Users\RelationManagers\CompaniesRelationManager;
use App\Models\AdminAuditLog;
use App\Services\Company\CompanyMembershipGuard;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CompanyMembershipEditTest extends TestCase
{
    public static function editScreens(): array
    {
        return [
            'companies on the user page' => [EditUser::class, CompaniesRelationManager::class],
            'users on the company page' => [EditCompany::class, UsersRelationManager::class],
        ];
    }

    #[DataProvider('editScreens')]
    public function test_admin_can_update_and_reactivate_a_membership(string $pageClass, string $managerClass): void
    {
        $this->withoutVite();
        $company = $this->createCompany();
        $otherCompany = $this->createCompany();
        $user = $this->createCompanyUser($company);
        $otherAdmin = $this->createCompanyUser($company);
        $user->companies()->attach($otherCompany, [
            'role' => CompanyRole::Employee->value,
            'is_active' => true,
        ]);
        $permissions = [CompanyPermission::ViewClients->value];
        $user->companies()->updateExistingPivot($company->id, [
            'permissions' => $permissions,
            'agenda_scope' => 'own',
            'access_version' => CompanyPermission::ACCESS_VERSION,
        ]);
        $actor = $this->createSuperAdmin();
        $this->actingAs($actor);

        [$owner, $related] = $pageClass === EditUser::class ? [$user, $company] : [$company, $user];
        $this->get($pageClass::getUrl(['record' => $owner], panel: 'admin'))
            ->assertOk()
            ->assertSeeLivewire($managerClass);
        app()->setLocale('pt_BR');

        $mount = fn () => Livewire::test($managerClass, ['ownerRecord' => $owner, 'pageClass' => $pageClass]);
        $edit = TestAction::make('edit')->table($related);

        $mount()->mountAction($edit)
            ->assertActionDataSet(['role' => CompanyRole::CompanyAdmin->value, 'is_active' => true])
            ->setActionData(['role' => CompanyRole::Manager->value, 'is_active' => false])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Salvo');

        $this->assertFalse($user->canAccessTenant($company));
        $this->assertTrue($user->canAccessTenant($otherCompany));
        $this->assertSame([$otherAdmin->id], $company->activeAdmins()->pluck('users.id')->all());

        $mount()->mountAction($edit)
            ->assertActionDataSet(['role' => CompanyRole::Manager->value, 'is_active' => false])
            ->setActionData(['role' => CompanyRole::Manager->value, 'is_active' => true])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Salvo');

        $membership = $user->companies()->whereKey($company->id)->sole()->pivot;
        $this->assertSame(CompanyRole::Manager, $membership->role);
        $this->assertTrue($membership->is_active);
        $this->assertSame($permissions, $membership->permissions);
        $this->assertSame('own', $membership->agenda_scope);
        $this->assertSame(CompanyPermission::ACCESS_VERSION, $membership->access_version);
        $this->assertTrue($user->canAccessTenant($company));
        $this->assertTrue($user->fresh()->is_active);
        $this->assertTrue($company->fresh()->is_active);
        $this->assertDatabaseHas('company_user', [
            'company_id' => $otherCompany->id,
            'user_id' => $user->id,
            'role' => CompanyRole::Employee->value,
            'is_active' => true,
        ]);

        $logs = AdminAuditLog::query()
            ->where('action', AdminAuditAction::CompanyMembershipUpdated->value)
            ->where('company_id', $company->id)
            ->where('subject_id', $user->id)
            ->where('actor_id', $actor->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $logs);
        $this->assertSame(CompanyRole::CompanyAdmin->value, $logs[0]->before['role']);
        $this->assertTrue($logs[0]->before['is_active']);
        $this->assertSame(CompanyRole::Manager->value, $logs[0]->after['role']);
        $this->assertFalse($logs[0]->after['is_active']);
        $this->assertSame($logs[0]->after, $logs[1]->before);
        $this->assertTrue($logs[1]->after['is_active']);
    }

    #[DataProvider('editScreens')]
    public function test_edit_explains_why_the_last_active_admin_cannot_be_disabled_or_demoted(string $pageClass, string $managerClass): void
    {
        $company = $this->createCompany();
        $admin = $this->createCompanyUser($company);
        $this->actingAs($this->createSuperAdmin());

        [$owner, $related] = $pageClass === EditUser::class ? [$admin, $company] : [$company, $admin];

        foreach ([
            ['role' => CompanyRole::CompanyAdmin->value, 'is_active' => false],
            ['role' => CompanyRole::Manager->value, 'is_active' => true],
        ] as $data) {
            Livewire::test($managerClass, ['ownerRecord' => $owner, 'pageClass' => $pageClass])
                ->callAction(TestAction::make('edit')->table($related), $data)
                ->assertNotified(CompanyMembershipGuard::LAST_ACTIVE_ADMIN_MESSAGE);

            $this->assertDatabaseHas('company_user', [
                'company_id' => $company->id,
                'user_id' => $admin->id,
                'role' => CompanyRole::CompanyAdmin->value,
                'is_active' => true,
            ]);
        }

        $this->assertDatabaseMissing(AdminAuditLog::class, [
            'action' => AdminAuditAction::CompanyMembershipUpdated->value,
            'company_id' => $company->id,
            'subject_id' => $admin->id,
        ]);
    }
}
