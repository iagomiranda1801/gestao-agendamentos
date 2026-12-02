<?php

namespace Tests\Feature\Admin;

use App\Enums\AdminAuditAction;
use App\Enums\CompanyRole;
use App\Filament\Admin\Resources\Companies\Pages\EditCompany;
use App\Filament\Admin\Resources\Companies\RelationManagers\UsersRelationManager;
use App\Filament\Admin\Resources\Users\Pages\EditUser;
use App\Filament\Admin\Resources\Users\RelationManagers\CompaniesRelationManager;
use App\Models\AdminAuditLog;
use App\Services\Company\CompanyMembershipGuard;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Tests\TestCase;

class CompanyMembershipDetachTest extends TestCase
{
    public function test_unlinks_an_admin_when_another_can_access_the_company(): void
    {
        $company = $this->createCompany(['name' => 'Minha Videira']);
        $otherCompany = $this->createCompany();
        $first = $this->createCompanyUser($company);
        $remaining = $this->createCompanyUser($company);
        $otherCompany->users()->attach($first, ['role' => CompanyRole::CompanyAdmin->value, 'is_active' => true]);
        $this->actingAs($this->createSuperAdmin());

        Livewire::test(CompaniesRelationManager::class, ['ownerRecord' => $first, 'pageClass' => EditUser::class])
            ->callAction(TestAction::make('detach')->table($company))
            ->assertHasNoActionErrors();

        $this->assertFalse($company->users()->whereKey($first)->exists());
        $this->assertTrue($otherCompany->users()->whereKey($first)->exists());
        $this->assertSame(1, $company->activeAdminsCount());
        $this->assertDatabaseHas(AdminAuditLog::class, [
            'action' => AdminAuditAction::CompanyMembershipDetached->value,
            'company_id' => $company->id,
            'subject_id' => $first->id,
        ]);

        $this->createCompanyUser($company, isActive: false);
        $this->createCompanyUser($company, ['is_active' => false]);
        $this->createCompanyUser($company, role: CompanyRole::Manager);
        Livewire::test(UsersRelationManager::class, ['ownerRecord' => $company, 'pageClass' => EditCompany::class])
            ->callAction(TestAction::make('detach')->table($remaining))
            ->assertNotified(CompanyMembershipGuard::LAST_ACTIVE_ADMIN_MESSAGE);

        $this->assertTrue($company->users()->whereKey($remaining)->exists());

        Livewire::test(UsersRelationManager::class, ['ownerRecord' => $company, 'pageClass' => EditCompany::class])
            ->callAction(TestAction::make('edit')->table($remaining), ['role' => CompanyRole::CompanyAdmin->value, 'is_active' => false])
            ->assertNotified(CompanyMembershipGuard::LAST_ACTIVE_ADMIN_MESSAGE);

        $this->assertSame([$remaining->id], $company->activeAdmins()->pluck('users.id')->all());
    }

    public function test_company_bulk_unlink_blocks_removing_all_active_admins(): void
    {
        $company = $this->createCompany();
        $first = $this->createCompanyUser($company);
        $remaining = $this->createCompanyUser($company);
        $employee = $this->createCompanyUser($company, role: CompanyRole::Employee);
        $this->actingAs($this->createSuperAdmin());

        $manager = ['ownerRecord' => $company, 'pageClass' => EditCompany::class];
        Livewire::test(UsersRelationManager::class, $manager)
            ->selectTableRecords([$first, $remaining, $employee])
            ->callAction(TestAction::make('detach')->table()->bulk())
            ->assertNotified(CompanyMembershipGuard::LAST_ACTIVE_ADMIN_MESSAGE);
        $this->assertSame(3, $company->users()->count());

        Livewire::test(UsersRelationManager::class, $manager)
            ->selectTableRecords([$first, $employee])
            ->callAction(TestAction::make('detach')->table()->bulk());

        $this->assertSame([$remaining->id], $company->users()->pluck('users.id')->all());
    }

    public function test_user_bulk_unlink_preserves_the_last_admin_in_each_company(): void
    {
        $company = $this->createCompany();
        $otherCompany = $this->createCompany();
        $user = $this->createCompanyUser($company);
        $otherCompany->users()->attach($user, ['role' => CompanyRole::CompanyAdmin->value, 'is_active' => true]);
        $this->createCompanyUser($company);
        $this->actingAs($this->createSuperAdmin());

        $manager = ['ownerRecord' => $user, 'pageClass' => EditUser::class];
        Livewire::test(CompaniesRelationManager::class, $manager)
            ->selectTableRecords([$company, $otherCompany])
            ->callAction(TestAction::make('detach')->table()->bulk())
            ->assertNotified(CompanyMembershipGuard::LAST_ACTIVE_ADMIN_MESSAGE);
        $this->assertSame(2, $user->companies()->count());

        $this->createCompanyUser($otherCompany);
        Livewire::test(CompaniesRelationManager::class, $manager)
            ->selectTableRecords([$company, $otherCompany])
            ->callAction(TestAction::make('detach')->table()->bulk());

        $this->assertSame(0, $user->companies()->count());
        $this->assertSame(1, $company->activeAdminsCount());
        $this->assertSame(1, $otherCompany->activeAdminsCount());
    }
}
