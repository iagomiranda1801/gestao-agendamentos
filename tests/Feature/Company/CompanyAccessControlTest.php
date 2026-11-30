<?php

namespace Tests\Feature\Company;

use App\Enums\CompanyPermission;
use App\Enums\CompanyPermission as Permission;
use App\Enums\CompanyRole;
use App\Filament\App\Pages\CalendarPage;
use App\Filament\App\Pages\IncomeExpenseReportPage;
use App\Filament\App\Pages\RegisterExpensePage;
use App\Filament\App\Resources\Appointments\AppointmentResource;
use App\Filament\App\Resources\Appointments\Pages\ListAppointments;
use App\Filament\App\Resources\Clients\ClientResource;
use App\Filament\App\Resources\ScheduleBlocks\ScheduleBlockResource;
use App\Filament\App\Resources\TeamMembers\Pages\CreateTeamMember;
use App\Filament\App\Resources\TeamMembers\Pages\EditTeamMember;
use App\Filament\App\Resources\TeamMembers\Pages\ListTeamMembers;
use App\Filament\App\Resources\TeamMembers\TeamMemberResource;
use App\Models\AdminAuditLog;
use App\Models\Appointment;
use App\Models\CashRegister;
use App\Models\CashSession;
use App\Models\Company;
use App\Models\ExpenseCategory;
use App\Models\Payable;
use App\Models\Professional;
use App\Models\User;
use App\Policies\AppointmentPolicy;
use App\Policies\CashSessionPolicy;
use App\Policies\FinancialReportPolicy;
use App\Policies\PayablePolicy;
use App\Services\Company\CompanyPermissionService;
use App\Services\Company\CompanyTeamService;
use App\Services\Dashboard\OperationalDashboardAggregator;
use App\Services\Financial\CashSessionService;
use App\Services\Financial\PayableService;
use App\Services\Scheduling\AppointmentService;
use App\Services\Scheduling\AppointmentStatusService;
use App\Services\Scheduling\ScheduleBlockService;
use Filament\Support\Enums\Width;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\CreatesSchedulingFixtures;
use Tests\TestCase;

class CompanyAccessControlTest extends TestCase
{
    use CreatesSchedulingFixtures;

    private function accessUser(Company $company, CompanyRole $role, array $permissions, string $scope = 'own'): User
    {
        $user = $this->createCompanyUser($company, role: $role);
        $company->users()->updateExistingPivot($user->id, ['access_version' => 2, 'permissions' => $permissions, 'agenda_scope' => $scope]);

        return $user;
    }

    private function appointment(array $setup, ?Professional $professional = null): Appointment
    {
        return app(AppointmentService::class)->createInternalAppointment($setup['company'], $setup['admin'], $setup['client'],
            $professional ?? $setup['professional'], $setup['service'], $setup['localStart']);
    }

    public function test_own_agenda_applies_to_calendar_list_details_and_tampered_filters(): void
    {
        $setup = $this->createBookableSetup();
        $own = $this->appointment($setup);
        $otherSetup = $this->createBookableSetup($setup['company']);
        $other = $this->appointment($otherSetup);
        $user = $this->accessUser($setup['company'], CompanyRole::Employee, [Permission::ViewAppointments->value]);
        $setup['professional']->update(['user_id' => $user->id]);
        $this->authenticateForAppTenant($user, $setup['company']);

        Livewire::test(ListAppointments::class)->assertCanSeeTableRecords([$own])->assertCanNotSeeTableRecords([$other]);
        $this->get(AppointmentResource::getUrl('view', ['record' => $other->id]))->assertNotFound();
        $this->assertFalse((new AppointmentPolicy)->update($user, $own));
        $this->assertFalse((new AppointmentPolicy)->start($user, $own));
        $this->assertFalse((new AppointmentPolicy)->complete($user, $own));
        $this->assertSame([$own->id], AppointmentResource::getEloquentQuery()->pluck('appointments.id')->all());

        $service = app(AppointmentService::class);
        $events = $service->fetchCalendarEvents($setup['company'], $user, $setup['localStart']->startOfDay()->utc(), $setup['localStart']->endOfDay()->utc());
        $this->assertCount(1, $events);
        $this->assertSame((string) $own->id, $events[0]['id']);
        $this->assertSame([], $service->fetchCalendarEvents($setup['company'], $user, $setup['localStart']->startOfDay()->utc(), $setup['localStart']->endOfDay()->utc(), ['professional_id' => $other->professional_id]));
    }

    public function test_missing_or_inactive_professional_never_grants_all_agendas(): void
    {
        $company = $this->createCompany();
        $user = $this->accessUser($company, CompanyRole::Employee, [Permission::ViewAppointments->value]);
        $this->authenticateForAppTenant($user, $company);
        $this->assertFalse(CalendarPage::canAccess());
        Professional::factory()->forCompany($company)->create(['user_id' => $user->id, 'is_active' => false]);
        $this->assertFalse(CalendarPage::canAccess());
        $this->assertFalse(app(CompanyPermissionService::class)->canAccessProfessional($user, $company, null));
    }

    public function test_all_agendas_does_not_grant_write_permission(): void
    {
        $setup = $this->createBookableSetup();
        $appointment = $this->appointment($setup);
        $user = $this->accessUser($setup['company'], CompanyRole::Employee, [Permission::ViewAppointments->value], 'all');
        $this->authenticateForAppTenant($user, $setup['company']);
        $this->assertTrue((new AppointmentPolicy)->view($user, $appointment));
        $this->assertFalse((new AppointmentPolicy)->create($user));
        $this->expectException(HttpException::class);
        app(AppointmentStatusService::class)->start($setup['company'], $user, $appointment);
    }

    public function test_accountant_can_consult_and_export_but_cannot_mutate_or_access_other_modules(): void
    {
        $company = $this->createCompany();
        $admin = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($admin, $company);
        $user = app(CompanyTeamService::class)->create($company, ['name' => 'Contador', 'email' => 'contador@example.test', 'password' => 'password123', 'role' => 'accountant']);
        $this->authenticateForAppTenant($user, $company);

        $this->assertTrue((new PayablePolicy)->viewAny($user));
        $this->assertTrue((new FinancialReportPolicy)->export($user));
        $this->assertFalse((new PayablePolicy)->create($user));
        $this->assertFalse((new CashSessionPolicy)->open($user));
        $this->assertFalse(RegisterExpensePage::canAccess());
        $this->assertFalse(CalendarPage::canAccess());
        $this->assertFalse(ClientResource::canViewAny());
        $this->assertFalse(TeamMemberResource::canViewAny());
        Livewire::test(IncomeExpenseReportPage::class)->assertSuccessful();
        $dashboard = app(OperationalDashboardAggregator::class)->aggregate($company);
        $this->assertSame(['stock', 'finance'], $dashboard['modules']);
        $this->assertCount(0, $dashboard['agenda']);
        $this->assertSame([], $dashboard['quickActions']);
    }

    public function test_report_view_does_not_imply_export_and_revocation_is_immediate(): void
    {
        $company = $this->createCompany();
        $user = $this->accessUser($company, CompanyRole::Accountant, [Permission::ViewFinancial->value, Permission::ViewFinancialReports->value]);
        $this->authenticateForAppTenant($user, $company);
        $this->assertTrue((new FinancialReportPolicy)->viewAny($user));
        $this->assertFalse((new FinancialReportPolicy)->export($user));
        Livewire::test(IncomeExpenseReportPage::class)->call('exportExcel')->assertForbidden();
        $company->users()->updateExistingPivot($user->id, ['permissions' => []]);
        $this->assertFalse((new FinancialReportPolicy)->viewAny($user));
    }

    public function test_disabled_module_and_inactive_membership_override_permissions(): void
    {
        $company = $this->createCompany(['enabled_modules' => ['scheduling']]);
        $user = $this->accessUser($company, CompanyRole::Accountant, [Permission::ViewFinancial->value, Permission::ViewAppointments->value], 'all');
        $access = app(CompanyPermissionService::class);
        $this->assertFalse($access->allows($user, $company, Permission::ViewFinancial));
        $company->users()->updateExistingPivot($user->id, ['is_active' => false]);
        $this->assertFalse($access->allows($user, $company, Permission::ViewAppointments));
        $company->users()->updateExistingPivot($user->id, ['is_active' => true]);
        $user->update(['is_active' => false]);
        $this->assertFalse($access->allows($user, $company, Permission::ViewAppointments));
    }

    public function test_admin_creates_user_through_form_and_access_changes_are_audited_without_passwords(): void
    {
        $company = $this->createCompany();
        $admin = $this->createCompanyUser($company);
        $professional = Professional::factory()->forCompany($company)->active()->create();
        $this->authenticateForAppTenant($admin, $company);
        Livewire::test(CreateTeamMember::class)->fillForm([
            'name' => 'Funcionário', 'email' => 'funcionario@example.test', 'password' => 'password123',
            'role' => 'employee', 'membership_active' => true, 'use_role_defaults' => true,
            'agenda_scope' => 'own', 'professional_id' => $professional->id,
        ])->call('create')->assertHasNoFormErrors();
        $user = User::query()->where('email', 'funcionario@example.test')->firstOrFail();
        $this->assertSame($user->id, $professional->fresh()->user_id);
        $this->assertSame(
            app(CompanyPermissionService::class)->profilePermissions(CompanyRole::Employee, $company),
            $company->users()->whereKey($user->id)->first()->pivot->permissions
        );
        $this->assertSame(Permission::ACCESS_VERSION, (int) $company->users()->whereKey($user->id)->first()->pivot->access_version);
        Livewire::test(EditTeamMember::class, ['record' => $user->id])->assertSuccessful()->fillForm([
            'use_role_defaults' => false,
            'permissions' => [],
            'permission_groups' => Permission::splitIntoGroups($company, []),
        ])->call('save')->assertHasNoFormErrors();
        $logs = AdminAuditLog::query()->where('company_id', $company->id)->where('subject_id', $user->id)->get();
        $this->assertCount(2, $logs);
        $this->assertSame($admin->id, $logs->last()->actor_id);
        $this->assertSame([], $logs->last()->after['permissions']);
        $this->assertStringNotContainsString('password', $logs->toJson());
    }

    public function test_user_cannot_manage_access_even_with_forged_manage_permissions_flag(): void
    {
        $company = $this->createCompany();
        $user = $this->accessUser($company, CompanyRole::Manager, [Permission::ManagePermissions->value], 'all');
        $this->authenticateForAppTenant($user, $company);
        $this->assertFalse(TeamMemberResource::canCreate());
        $this->expectException(HttpException::class);
        app(CompanyTeamService::class)->create($company, ['name' => 'Outro', 'email' => 'outro@example.test', 'password' => 'password123', 'role' => 'company_admin']);
    }

    public function test_cross_company_identity_cannot_be_changed_by_company_admin(): void
    {
        $company = $this->createCompany();
        $other = $this->createCompany();
        $admin = $this->createCompanyUser($company);
        $user = $this->createCompanyUser($company, role: CompanyRole::Employee);
        $other->users()->attach($user, ['role' => 'employee', 'is_active' => true]);
        $this->authenticateForAppTenant($admin, $company);
        $this->expectException(ValidationException::class);
        app(CompanyTeamService::class)->update($company, $user, ['name' => $user->name, 'email' => 'changed@example.test', 'role' => 'employee']);
    }

    public function test_permissions_are_independent_for_each_company(): void
    {
        $a = $this->createCompany();
        $b = $this->createCompany();
        $user = $this->accessUser($a, CompanyRole::Accountant, [Permission::ViewFinancial->value]);
        $b->users()->attach($user, ['role' => 'employee', 'is_active' => true, 'access_version' => 2, 'permissions' => [Permission::ViewAppointments->value], 'agenda_scope' => 'all']);
        $access = app(CompanyPermissionService::class);
        $this->assertTrue($access->allows($user, $a, Permission::ViewFinancial));
        $this->assertFalse($access->allows($user, $b, Permission::ViewFinancial));
        $this->assertFalse($access->allows($user, $a, Permission::ViewAppointments));
        $this->assertTrue($access->allows($user, $b, Permission::ViewAppointments));
    }

    public function test_invalid_permissions_and_foreign_professional_are_rejected(): void
    {
        $company = $this->createCompany(['enabled_modules' => ['scheduling']]);
        $admin = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($admin, $company);
        $this->expectException(ValidationException::class);
        app(CompanyTeamService::class)->create($company, ['name' => 'Teste', 'email' => 'teste@example.test', 'password' => 'password123', 'role' => 'employee',
            'use_role_defaults' => false, 'permissions' => [Permission::ViewFinancial->value],
            'professional_id' => Professional::factory()->forCompany($this->createCompany())->active()->create()->id]);
    }

    public function test_last_admin_cannot_be_disabled_or_demoted(): void
    {
        $company = $this->createCompany();
        $admin = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($admin, $company);
        $this->expectException(ValidationException::class);
        app(CompanyTeamService::class)->update($company, $admin, ['name' => $admin->name, 'email' => $admin->email, 'role' => 'employee']);
    }

    public function test_legacy_manager_preserves_access_until_explicitly_reviewed(): void
    {
        $company = $this->createCompany();
        $manager = $this->createCompanyUser($company, role: CompanyRole::Manager);
        $this->authenticateForAppTenant($manager, $company);
        $this->assertTrue((new PayablePolicy)->create($manager));
        $this->assertTrue(CalendarPage::canAccess());
        $company->users()->updateExistingPivot($manager->id, ['access_version' => 2, 'permissions' => [Permission::ViewFinancial->value], 'agenda_scope' => 'all']);
        $this->assertFalse((new PayablePolicy)->create($manager));
        $this->assertFalse(CalendarPage::canAccess());
    }

    public function test_accountant_is_denied_at_financial_service_boundaries(): void
    {
        $company = $this->createCompany();
        $user = $this->accessUser($company, CompanyRole::Accountant, [Permission::ViewFinancial->value], 'all');
        $actions = [
            fn () => app(PayableService::class)->createDraft($company, new ExpenseCategory, [], $user),
            fn () => app(CashSessionService::class)->open($company, new CashRegister, $user, '0.00'),
            fn () => app(CashSessionService::class)->close($company, new CashSession, $user, '0.00'),
            fn () => app(CashSessionService::class)->withdrawal($company, new CashSession, $user, '10.00', 'Teste'),
            fn () => app(PayableService::class)->cancelManualExpense($company, new Payable, $user, 'Teste'),
        ];
        foreach ($actions as $action) {
            try {
                $action();
                $this->fail('A operação financeira deveria ter sido bloqueada.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
    }

    public function test_agenda_scope_also_restricts_writes_and_target_professional(): void
    {
        $setup = $this->createBookableSetup();
        $own = $this->appointment($setup);
        $otherSetup = $this->createBookableSetup($setup['company']);
        $other = $this->appointment($otherSetup);
        $user = $this->accessUser($setup['company'], CompanyRole::Employee, [Permission::ViewAppointments->value, Permission::EditAppointments->value, Permission::CreateAppointments->value]);
        $setup['professional']->update(['user_id' => $user->id]);
        $actions = [
            fn () => app(AppointmentService::class)->updateAppointment($setup['company'], $user, $other, []),
            fn () => app(AppointmentService::class)->updateAppointment($setup['company'], $user, $own, ['professional_id' => $other->professional_id]),
            fn () => app(AppointmentService::class)->reschedule($setup['company'], $user, $other, $setup['localStart']->addDay()),
            fn () => app(AppointmentService::class)->createInternalAppointment($setup['company'], $user, $setup['client'], $otherSetup['professional'], $setup['service'], $setup['localStart']),
        ];
        foreach ($actions as $action) {
            try {
                $action();
                $this->fail('A agenda de outro profissional deveria estar bloqueada.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
    }

    public function test_own_agenda_dashboard_does_not_include_other_professionals(): void
    {
        $setup = $this->createBookableSetup();
        $own = $this->appointment($setup);
        $other = $this->appointment($this->createBookableSetup($setup['company']));
        $user = $this->accessUser($setup['company'], CompanyRole::Employee, [Permission::ViewAppointments->value]);
        $setup['professional']->update(['user_id' => $user->id]);
        $this->authenticateForAppTenant($user, $setup['company']);
        $this->travelTo($setup['localStart']);
        $dashboard = app(OperationalDashboardAggregator::class)->aggregate($setup['company']);
        $this->assertSame([$own->id], $dashboard['agenda']->modelKeys());
        $this->assertSame('1', $dashboard['cards'][0]['value']);
        $this->assertSame(['scheduling'], $dashboard['modules']);
        $this->assertFalse((new AppointmentPolicy)->view($user, $other));
    }

    public function test_reactivating_membership_preserves_saved_permissions(): void
    {
        $company = $this->createCompany();
        $admin = $this->createCompanyUser($company);
        $user = $this->accessUser($company, CompanyRole::Accountant, [Permission::ViewFinancial->value, Permission::ViewFinancialReports->value], 'all');
        $company->users()->updateExistingPivot($user->id, ['is_active' => false]);
        $this->authenticateForAppTenant($admin, $company);
        $expected = app(CompanyPermissionService::class)->configuredPermissions($user, $company);
        Livewire::test(EditTeamMember::class, ['record' => $user->id])
            ->assertFormSet(['permissions' => $expected])
            ->fillForm(['membership_active' => true])->call('save')->assertHasNoFormErrors();
        $this->assertContains(Permission::ViewFinancial->value, $expected);
        $this->assertContains(Permission::ViewFinancialReports->value, $expected);
        $this->assertTrue(app(CompanyPermissionService::class)->allows($user, $company, Permission::ViewFinancial));
        $this->assertTrue(app(CompanyPermissionService::class)->allows($user, $company, Permission::ViewFinancialReports));
    }

    public function test_schedule_blocks_respect_own_agenda_on_queries_and_mutations(): void
    {
        $setup = $this->createBookableSetup();
        $otherProfessional = Professional::factory()->forCompany($setup['company'])->active()->create();
        $service = app(ScheduleBlockService::class);
        $data = ['type' => 'manual', 'title' => 'Bloqueio', 'start_date' => $setup['localStart']->toDateString(),
            'start_time' => '09:00', 'end_date' => $setup['localStart']->toDateString(), 'end_time' => '10:00'];
        $own = $service->create($setup['company'], $setup['admin'], [...$data, 'professional_id' => $setup['professional']->id]);
        $other = $service->create($setup['company'], $setup['admin'], [...$data, 'professional_id' => $otherProfessional->id]);
        $user = $this->accessUser($setup['company'], CompanyRole::Employee, [Permission::ViewAppointments->value, Permission::ManageScheduleBlocks->value]);
        $setup['professional']->update(['user_id' => $user->id]);
        $this->authenticateForAppTenant($user, $setup['company']);
        $this->assertSame([$own->id], ScheduleBlockResource::getEloquentQuery()->pluck('id')->all());
        foreach ([fn () => $service->changeStatus($setup['company'], $other, false),
            fn () => $service->update($setup['company'], $own, [...$data, 'professional_id' => $otherProfessional->id]),
            fn () => $service->create($setup['company'], $user, $data)] as $action) {
            try {
                $action();
                $this->fail('A operação deveria respeitar a própria agenda.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
    }

    public function test_company_admin_can_see_and_manage_team_permissions(): void
    {
        $company = $this->createCompany();
        $admin = $this->createCompanyUser($company);
        $member = $this->createCompanyUser($company, role: CompanyRole::Employee);
        $this->authenticateForAppTenant($admin, $company);

        $this->assertTrue(TeamMemberResource::canViewAny());
        $this->assertTrue(TeamMemberResource::canAccess());
        $this->assertTrue(TeamMemberResource::canCreate());
        $this->assertTrue(TeamMemberResource::canEdit($member));
        $this->assertTrue(TeamMemberResource::canView($member));
        $this->assertFalse($admin->is_super_admin);

        Livewire::test(ListTeamMembers::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$admin, $member])
            ->assertActionVisible('create')
            ->assertTableActionVisible('edit', $member);

        $this->get(TeamMemberResource::getUrl('index', ['tenant' => $company], panel: 'app', tenant: $company))->assertOk();
        $this->get(TeamMemberResource::getUrl('edit', ['tenant' => $company, 'record' => $member], panel: 'app', tenant: $company))->assertOk();

        Livewire::test(EditTeamMember::class, ['record' => $member->id])
            ->assertSuccessful()
            ->assertFormFieldExists('permissions')
            ->assertFormFieldIsVisible('permission_groups.scheduling')
            ->fillForm([
                'use_role_defaults' => false,
                'permissions' => [Permission::ManagePermissions->value, Permission::ViewAppointments->value],
                'permission_groups' => [
                    'scheduling' => [Permission::ViewAppointments->value],
                    'settings' => [Permission::ManagePermissions->value],
                ],
                'role' => CompanyRole::Employee->value,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $member->refresh();
        $this->assertFalse($member->is_super_admin);
        $this->assertNotContains(Permission::ManagePermissions->value, $company->users()->whereKey($member->id)->first()->pivot->permissions ?? []);
    }

    public function test_regular_member_cannot_access_team_permissions(): void
    {
        $company = $this->createCompany();
        $member = $this->createCompanyUser($company, role: CompanyRole::Employee);
        $this->authenticateForAppTenant($member, $company);

        $this->assertFalse(TeamMemberResource::canViewAny());
        $this->assertFalse(TeamMemberResource::canAccess());
        $this->assertFalse(TeamMemberResource::canCreate());
        $this->assertFalse(TeamMemberResource::canEdit($member));
        $this->assertFalse(TeamMemberResource::canView($member));

        Livewire::test(ListTeamMembers::class)->assertForbidden();
        $this->get(TeamMemberResource::getUrl('index', ['tenant' => $company], panel: 'app', tenant: $company))->assertForbidden();
        $this->get(TeamMemberResource::getUrl('edit', ['tenant' => $company, 'record' => $member], panel: 'app', tenant: $company))->assertForbidden();
    }

    public function test_company_admin_cannot_manage_users_from_another_company(): void
    {
        $company = $this->createCompany();
        $other = $this->createCompany();
        $admin = $this->createCompanyUser($company);
        $foreign = $this->createCompanyUser($other);
        $this->authenticateForAppTenant($admin, $company);

        $this->assertFalse(TeamMemberResource::canEdit($foreign));
        $this->assertFalse(TeamMemberResource::canView($foreign));
        $this->assertFalse(TeamMemberResource::getEloquentQuery()->whereKey($foreign->id)->exists());

        $this->get(TeamMemberResource::getUrl('edit', ['tenant' => $company, 'record' => $foreign], panel: 'app', tenant: $company))->assertNotFound();

        try {
            app(CompanyTeamService::class)->update($company, $foreign, [
                'name' => $foreign->name,
                'email' => $foreign->email,
                'role' => CompanyRole::Employee->value,
            ]);
            $this->fail('A alteração de um usuário de outra empresa deveria ser bloqueada.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }

    public function test_company_admin_cannot_grant_platform_super_admin(): void
    {
        $company = $this->createCompany();
        $admin = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($admin, $company);

        Livewire::test(CreateTeamMember::class)->fillForm([
            'name' => 'Novo colaborador',
            'email' => 'novo-acesso@example.test',
            'password' => 'password123',
            'role' => CompanyRole::Employee->value,
            'membership_active' => true,
            'use_role_defaults' => true,
        ])->call('create')->assertHasNoFormErrors();

        $created = User::query()->where('email', 'novo-acesso@example.test')->firstOrFail();
        $this->assertFalse($created->is_super_admin);
        $this->assertFalse($created->isPlatformAdmin());
        $this->assertFalse(app(CompanyPermissionService::class)->allows($created, $company, Permission::ManagePermissions));
    }

    public function test_selecting_a_role_shows_default_permissions_immediately(): void
    {
        $company = $this->createCompany();
        $admin = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($admin, $company);
        $expected = app(CompanyPermissionService::class)->profilePermissions(CompanyRole::Receptionist, $company);
        $summary = CompanyPermission::summaryText($expected, $company);

        $component = Livewire::test(CreateTeamMember::class)->assertSuccessful();
        $this->assertSame(Width::Full, $component->instance()->getMaxContentWidth());

        $component->fillForm(['role' => CompanyRole::Receptionist->value])
            ->set('data.role', CompanyRole::Receptionist->value)
            ->assertFormSet([
                'use_role_defaults' => true,
                'agenda_scope' => 'all',
                'permissions' => $expected,
            ])
            ->assertFormFieldIsVisible('permission_groups.scheduling')
            ->assertFormFieldIsDisabled('permission_groups.scheduling')
            ->assertSee($summary);

        $component->set('data.use_role_defaults', false)
            ->assertFormFieldIsEnabled('permission_groups.scheduling')
            ->assertFormSet(['permissions' => $expected, 'use_role_defaults' => false])
            ->assertSee($summary);
    }

    public function test_saving_with_role_defaults_stores_the_profile_permissions(): void
    {
        $company = $this->createCompany();
        $admin = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($admin, $company);
        $expected = app(CompanyPermissionService::class)->profilePermissions(CompanyRole::Receptionist, $company);

        Livewire::test(CreateTeamMember::class)->fillForm([
            'name' => 'Recepcionista',
            'email' => 'recepcao-padrao@example.test',
            'password' => 'password123',
            'role' => CompanyRole::Receptionist->value,
            'membership_active' => true,
            'use_role_defaults' => true,
        ])->call('create')->assertHasNoFormErrors();

        $user = User::query()->where('email', 'recepcao-padrao@example.test')->firstOrFail();
        $this->assertEqualsCanonicalizing($expected, $company->users()->whereKey($user->id)->first()->pivot->permissions);
        $this->assertFalse($user->is_super_admin);
        $this->assertNotContains(Permission::ManagePermissions->value, $company->users()->whereKey($user->id)->first()->pivot->permissions);
    }
}
