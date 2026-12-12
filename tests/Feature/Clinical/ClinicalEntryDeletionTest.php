<?php

namespace Tests\Feature\Clinical;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\CompanyProfile;
use App\Enums\CompanyRole;
use App\Filament\App\Resources\Clients\ClientResource;
use App\Filament\App\Resources\ClinicalEntries\ClinicalEntryResource;
use App\Filament\App\Resources\ClinicalEntries\Pages\ListClinicalEntries;
use App\Models\Client;
use App\Models\Company;
use App\Models\DentalClinicalEntry;
use App\Models\Professional;
use App\Models\User;
use App\Services\Clinical\DentalClinicalEntryService;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ClinicalEntryDeletionTest extends TestCase
{
    public function test_author_can_confirm_deletion_after_cancelling_the_first_attempt(): void
    {
        [$company, $author, $patient, $entry] = $this->draft();
        $this->authenticateForAppTenant($author, $company);

        $action = TestAction::make('delete')->table($entry);
        $page = Livewire::test(ListClinicalEntries::class)
            ->assertActionVisible($action)
            ->mountAction($action)
            ->assertActionMounted($action);

        $modal = $page->instance()->getMountedAction();
        $this->assertSame('Excluir rascunho de evolução?', $modal->getModalHeading());
        $this->assertSame($patient->name.' · 02/12/2026 09:00', $modal->getModalDescription());
        $page->unmountAction()->assertCanSeeTableRecords([$entry]);
        $this->assertNotSoftDeleted($entry);

        $page->callAction($action)
            ->assertNotified('Rascunho excluído')
            ->assertCanNotSeeTableRecords([$entry]);
        $this->assertSoftDeleted($entry);
        $this->assertDatabaseHas('clinical_audit_events', [
            'action' => 'clinical_entry.deleted',
            'company_id' => $company->id,
            'client_id' => $patient->id,
            'user_id' => $author->id,
            'entity_id' => $entry->id,
            'entity_type' => $entry->getMorphClass(),
        ]);
        $this->assertSame(1, $patient->clinicalAuditEvents()->where('action', 'clinical_entry.deleted')->count());
        $this->get(ClientResource::getUrl('view', ['record' => $patient]))
            ->assertOk()->assertDontSee('Procedimento do rascunho');
        foreach (['view', 'edit'] as $route) {
            $this->get(ClinicalEntryResource::getUrl($route, ['record' => $entry]))->assertNotFound();
        }
    }

    public function test_draft_deletion_is_denied_outside_the_author_permissions_and_tenant(): void
    {
        [$company, $author, , $entry] = $this->draft();
        $otherAuthor = $this->createCompanyUser($company, role: CompanyRole::Dentist);
        $otherCompany = $this->createCompany();
        $otherTenantUser = $this->createCompanyUser($otherCompany);
        $company->users()->updateExistingPivot($author->id, [
            'access_version' => CompanyPermission::ACCESS_VERSION,
            'permissions' => [CompanyPermission::ViewClinicalRecords->value],
        ]);

        $action = TestAction::make('delete')->table($entry);
        foreach ([$otherAuthor, $author] as $user) {
            $this->authenticateForAppTenant($user, $company);
            Livewire::test(ListClinicalEntries::class)->assertActionHidden($action);
        }

        $service = app(DentalClinicalEntryService::class);
        foreach ([$otherAuthor, $author] as $user) {
            try {
                $service->deleteDraft($company, $entry, $user);
                $this->fail('A exclusão deveria ser bloqueada.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        try {
            $service->deleteDraft($otherCompany, $entry, $otherTenantUser);
            $this->fail('A exclusão de outra empresa deveria ser bloqueada.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(DentalClinicalEntry::class, $exception->getModel());
        }

        $this->assertNotSoftDeleted($entry);
        $this->assertDatabaseMissing('clinical_audit_events', ['action' => 'clinical_entry.deleted', 'entity_id' => $entry->id]);
    }

    public function test_open_confirmation_cannot_delete_an_entry_finalized_in_another_request(): void
    {
        [$company, $author, , $entry] = $this->draft();
        $this->authenticateForAppTenant($author, $company);

        $action = TestAction::make('delete')->table($entry);
        $page = Livewire::test(ListClinicalEntries::class)->mountAction($action);
        app(DentalClinicalEntryService::class)->finalize($company, $entry, $author);

        $page->callMountedAction()
            ->assertNotified('Evoluções finalizadas são imutáveis. Use um adendo.')
            ->assertCanSeeTableRecords([$entry]);
        Livewire::test(ListClinicalEntries::class)->assertActionHidden($action);
        $this->assertNotSoftDeleted($entry);
        $this->assertDatabaseMissing('clinical_audit_events', ['action' => 'clinical_entry.deleted', 'entity_id' => $entry->id]);
    }

    /** @return array{Company, User, Client, DentalClinicalEntry} */
    private function draft(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 15:00:00', 'UTC'));
        $company = $this->createCompany([
            'business_profile' => CompanyProfile::Clinic,
            'enabled_modules' => [CompanyModule::Scheduling->value, CompanyModule::ClinicalRecords->value],
            'timezone' => 'America/Sao_Paulo',
        ]);
        $author = $this->createCompanyUser($company, role: CompanyRole::Dentist);
        $professional = Professional::factory()->forCompany($company)->linkedToUser($author)->active()->create();
        $patient = Client::factory()->forCompany($company)->create();
        $entry = app(DentalClinicalEntryService::class)->createDraft($company, $patient, $professional, $author, [
            'occurred_at' => '2026-12-02 12:00:00',
            'procedure_performed' => 'Procedimento do rascunho',
        ]);

        return [$company, $author, $patient, $entry];
    }
}
