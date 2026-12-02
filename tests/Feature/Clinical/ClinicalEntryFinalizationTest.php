<?php

namespace Tests\Feature\Clinical;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\CompanyProfile;
use App\Enums\CompanyRole;
use App\Filament\App\Resources\Clients\Pages\ViewPatientRecord;
use App\Filament\App\Resources\ClinicalEntries\ClinicalEntryResource;
use App\Filament\App\Resources\ClinicalEntries\Pages\CreateClinicalEntry;
use App\Filament\App\Resources\ClinicalEntries\Pages\EditClinicalEntry;
use App\Filament\App\Resources\ClinicalEntries\Pages\ListClinicalEntries;
use App\Filament\App\Resources\ClinicalEntries\Pages\ViewClinicalEntry;
use App\Models\Client;
use App\Models\ClinicalAuditEvent;
use App\Models\DentalClinicalEntry;
use App\Models\Professional;
use App\Services\Clinical\DentalClinicalEntryService;
use App\Services\Clinical\DentalClinicSettingService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ClinicalEntryFinalizationTest extends TestCase
{
    private function setupEntry(): array
    {
        $company = $this->createCompany([
            'business_profile' => CompanyProfile::Clinic,
            'enabled_modules' => [CompanyModule::Scheduling->value, CompanyModule::ClinicalRecords->value],
        ]);
        $author = $this->createCompanyUser($company, role: CompanyRole::Dentist);
        $professional = Professional::factory()->forCompany($company)->linkedToUser($author)->active()->create();
        $client = Client::factory()->forCompany($company)->create();
        $entry = app(DentalClinicalEntryService::class)->createDraft($company, $client, $professional, $author, [
            'clinical_assessment' => 'Avaliação anterior', 'procedure_performed' => 'Conduta anterior',
        ]);
        $this->authenticateForAppTenant($author, $company);

        return [$company, $author, $professional, $client, $entry];
    }

    public function test_lists_show_registration_time_in_sao_paulo_even_when_the_clinical_date_is_in_the_future(): void
    {
        $this->travelTo(Carbon::parse('2026-11-09 23:00:00', 'UTC'));
        [$company, $author, $professional, $client, $earlier] = $this->setupEntry();
        $earlier->forceFill(['occurred_at' => '2026-12-13 01:49:00'])->save();
        $this->travelTo(Carbon::parse('2026-11-10 01:15:00', 'UTC'));
        $later = app(DentalClinicalEntryService::class)->createDraft($company, $client, $professional, $author, [
            'occurred_at' => '2026-11-08 17:25:00',
            'procedure_performed' => 'Registro mais recente',
        ]);

        Livewire::test(ListClinicalEntries::class)
            ->assertCanSeeTableRecords([$later, $earlier], inOrder: true)
            ->assertSee('Data do registro')
            ->assertSeeInOrder(['09/11/2026 22:15', '09/11/2026 20:00'])
            ->assertDontSee('12/12/2026 22:49');

        $patient = Livewire::test(ViewPatientRecord::class, ['record' => $client->id])
            ->assertSeeInOrder(['09/11/2026 22:15', '09/11/2026 20:00'])
            ->assertDontSee('12/12/2026 22:49')
            ->call('$refresh');
        $patient->assertSeeHtmlInOrder(['09/11/2026 22:15', '09/11/2026 20:00']);

        Livewire::test(ViewClinicalEntry::class, ['record' => $later->id])
            ->assertSeeInOrder(['Data do registro', '09/11/2026 22:15', 'Data do atendimento', '08/11/2026 14:25']);

        $this->assertSame('2026-12-13 01:49:00', $earlier->fresh()->getRawOriginal('occurred_at'));
    }

    public function test_registration_order_is_stable_when_entries_have_the_same_timestamp(): void
    {
        $this->travelTo(Carbon::parse('2026-11-09 23:00:00', 'UTC'));
        [$company, $author, $professional, $client, $earlier] = $this->setupEntry();
        $later = app(DentalClinicalEntryService::class)->createDraft($company, $client, $professional, $author, [
            'procedure_performed' => 'Registro de desempate',
        ]);

        $this->assertTrue($earlier->created_at->equalTo($later->created_at));
        Livewire::test(ListClinicalEntries::class)
            ->assertCanSeeTableRecords([$later, $earlier], inOrder: true)
            ->call('$refresh')
            ->assertCanSeeTableRecords([$later, $earlier], inOrder: true);

        Livewire::test(ViewPatientRecord::class, ['record' => $client->id])
            ->assertSeeHtmlInOrder(['Registro de desempate', 'Conduta anterior'])
            ->call('$refresh')
            ->assertSeeHtmlInOrder(['Registro de desempate', 'Conduta anterior']);
    }

    public function test_finalization_addenda_and_audit_use_local_time_across_utc_midnight(): void
    {
        $this->travelTo(Carbon::parse('2026-11-10 01:00:00', 'UTC'));
        [$company, $author, , $client, $entry] = $this->setupEntry();
        $company->users()->updateExistingPivot($author->id, ['role' => CompanyRole::CompanyAdmin->value]);
        $service = app(DentalClinicalEntryService::class);
        $this->travelTo(Carbon::parse('2026-11-10 01:05:00', 'UTC'));
        $service->finalize($company, $entry, $author);
        $this->travelTo(Carbon::parse('2026-11-10 01:10:00', 'UTC'));
        $service->addAddendum($company, $entry, $author, 'Complemento', 'Orientação complementar');
        $snapshot = $entry->fresh()->getRawOriginal();

        Livewire::test(ViewClinicalEntry::class, ['record' => $entry->id])
            ->assertSee('09/11/2026 22:00')
            ->assertSee('09/11/2026 22:05')
            ->assertSee('09/11/2026 22:10')
            ->assertDontSee('10/11/2026 01:05');
        Livewire::test(ViewPatientRecord::class, ['record' => $client->id])
            ->assertSee('Histórico de acesso e alterações')
            ->assertSee('09/11/2026 22:05')
            ->assertSee('09/11/2026 22:10')
            ->assertDontSee('10/11/2026 01:05')
            ->call('$refresh')
            ->assertSee('09/11/2026 22:10');

        $this->assertSame($snapshot, $entry->fresh()->getRawOriginal());
    }

    public function test_creation_with_preselected_patient_prefills_local_time_and_saves_in_utc(): void
    {
        $this->travelTo(Carbon::parse('2026-11-09 23:00:00', 'UTC'));
        [, , $professional, $client] = $this->setupEntry();

        Livewire::withQueryParams(['client_id' => $client->id])->test(CreateClinicalEntry::class)
            ->assertSet('data.client_id', $client->id)
            ->assertSet('data.occurred_at', '2026-11-09 20:00')
            ->fillForm(['professional_id' => $professional->id])
            ->call('create')
            ->assertHasNoFormErrors();

        $entry = DentalClinicalEntry::latest('id')->firstOrFail();
        $this->assertSame('2026-11-09 23:00:00', $entry->getRawOriginal('occurred_at'));
        $this->assertSame('2026-11-09 23:00:00', $entry->getRawOriginal('created_at'));

        Livewire::test(EditClinicalEntry::class, ['record' => $entry->id])
            ->assertSet('data.occurred_at', '2026-11-09 20:00')
            ->set('data.occurred_at', '2026-11-09T18:40')
            ->call('save')
            ->assertHasNoFormErrors();

        $entry->refresh();
        $this->assertSame('2026-11-09 21:40:00', $entry->getRawOriginal('occurred_at'));
        $this->assertSame('2026-11-09 23:00:00', $entry->getRawOriginal('created_at'));
    }

    public function test_forms_reject_a_future_clinical_date_when_creating_saving_and_finalizing(): void
    {
        $this->travelTo(Carbon::parse('2026-11-09 23:00:00', 'UTC'));
        [, , $professional, $client, $entry] = $this->setupEntry();
        $future = '2026-11-09T20:01';

        Livewire::test(CreateClinicalEntry::class)
            ->fillForm(['client_id' => $client->id, 'professional_id' => $professional->id])
            ->set('data.occurred_at', $future)
            ->call('create')
            ->assertHasFormErrors(['occurred_at' => 'before_or_equal'])
            ->assertSee(DentalClinicalEntryService::FUTURE_OCCURRENCE_MESSAGE);

        Livewire::test(EditClinicalEntry::class, ['record' => $entry->id])
            ->set('data.occurred_at', $future)
            ->call('save')
            ->assertHasFormErrors(['occurred_at' => 'before_or_equal']);

        Livewire::test(EditClinicalEntry::class, ['record' => $entry->id])
            ->set('data.occurred_at', $future)
            ->callAction('finalize')
            ->assertHasErrors(['data.occurred_at'])
            ->assertNoRedirect();

        $this->assertSame(1, DentalClinicalEntry::query()->count());
        $this->assertSame('draft', $entry->fresh()->status);
        $this->assertSame('2026-11-09 23:00:00', $entry->fresh()->getRawOriginal('occurred_at'));
    }

    public function test_service_rejects_future_dates_and_requires_a_legacy_draft_to_be_corrected(): void
    {
        $this->travelTo(Carbon::parse('2026-11-09 23:00:00', 'UTC'));
        [$company, $author, $professional, $client, $entry] = $this->setupEntry();
        $service = app(DentalClinicalEntryService::class);
        $future = ['occurred_at' => '2026-11-09T20:01:00-03:00'];
        $entry->forceFill(['occurred_at' => '2026-12-13 01:49:00'])->save();

        foreach ([
            fn () => $service->createDraft($company, $client, $professional, $author, $future),
            fn () => $service->updateDraft($company, $entry, $author, $future),
            fn () => $service->updateDraft($company, $entry, $author, ['guidance' => 'Não deve persistir']),
            fn () => $service->finalize($company, $entry, $author),
        ] as $save) {
            try {
                $save();
                $this->fail('Uma data de atendimento futura foi aceita.');
            } catch (ValidationException $exception) {
                $this->assertSame([DentalClinicalEntryService::FUTURE_OCCURRENCE_MESSAGE], $exception->errors()['occurred_at']);
            }
        }

        $this->assertSame(1, DentalClinicalEntry::query()->count());
        $this->assertSame('draft', $entry->fresh()->status);
        $this->assertNull($entry->fresh()->guidance);

        $service->updateAndFinalize($company, $entry, $author, ['occurred_at' => '2026-11-09T18:40:00-03:00']);

        $this->assertSame('finalized', $entry->status);
        $this->assertSame('2026-11-09 21:40:00', $entry->getRawOriginal('occurred_at'));
    }

    public function test_finalize_saves_current_form_and_redirects_to_accessible_read_only_view(): void
    {
        [$company, $author, $professional, $client, $entry] = $this->setupEntry();

        Livewire::test(EditClinicalEntry::class, ['record' => $entry->id])
            ->fillForm(['clinical_assessment' => 'Avaliação revisada', 'guidance' => 'Orientação atualizada'])
            ->callAction('finalize')
            ->assertHasNoFormErrors()
            ->assertNotified('Evolução finalizada')
            ->assertRedirect(ClinicalEntryResource::getUrl('view', ['record' => $entry]));

        $entry->refresh();
        $this->assertSame('finalized', $entry->status);
        $this->assertNotNull($entry->finalized_at);
        $this->assertSame('Avaliação revisada', $entry->clinical_assessment);
        $this->assertSame('Orientação atualizada', $entry->guidance);
        $this->assertSame($author->id, $entry->author_id);
        $this->assertSame($professional->id, $entry->professional_id);
        $this->assertSame($client->id, $entry->client_id);
        $this->get(ClinicalEntryResource::getUrl('view', ['record' => $entry]))
            ->assertOk()->assertSee('Avaliação revisada')->assertSee('Finalizada');
        $this->get(ClinicalEntryResource::getUrl('edit', ['record' => $entry]))->assertForbidden();
        foreach (['clinical_entry.updated', 'clinical_entry.finalized', 'clinical_entry.viewed'] as $event) {
            $this->assertDatabaseHas('clinical_audit_events', ['entity_id' => $entry->id, 'action' => $event, 'user_id' => $author->id]);
        }
    }

    public function test_validation_failure_rolls_back_edits_and_audit_and_keeps_form_open(): void
    {
        [, , , , $entry] = $this->setupEntry();

        Livewire::test(EditClinicalEntry::class, ['record' => $entry->id])
            ->fillForm(['clinical_assessment' => null, 'procedure_performed' => null, 'guidance' => 'Não deve persistir'])
            ->callAction('finalize')
            ->assertHasErrors(['data.clinical_assessment'])
            ->assertNoRedirect();

        $entry->refresh();
        $this->assertSame('draft', $entry->status);
        $this->assertSame('Avaliação anterior', $entry->clinical_assessment);
        $this->assertNull($entry->guidance);
        $this->assertNull($entry->finalized_at);
        $this->assertDatabaseMissing('clinical_audit_events', ['entity_id' => $entry->id, 'action' => 'clinical_entry.updated']);
        $this->assertDatabaseMissing('clinical_audit_events', ['entity_id' => $entry->id, 'action' => 'clinical_entry.finalized']);
    }

    public function test_saving_draft_and_creating_entry_still_open_editable_records(): void
    {
        [, , $professional, $client, $entry] = $this->setupEntry();
        Livewire::test(EditClinicalEntry::class, ['record' => $entry->id])
            ->fillForm(['guidance' => 'Salvar rascunho'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('draft', $entry->fresh()->status);
        $this->assertSame('Salvar rascunho', $entry->fresh()->guidance);

        $page = Livewire::test(CreateClinicalEntry::class)->fillForm([
            'client_id' => $client->id, 'professional_id' => $professional->id,
            'clinical_assessment' => 'Nova avaliação',
        ])->call('create')->assertHasNoFormErrors();
        $new = DentalClinicalEntry::latest('id')->firstOrFail();
        $this->assertNotSame($entry->id, $new->id);
        $this->assertSame('draft', $new->status);
        $page->assertRedirect(ClinicalEntryResource::getUrl('edit', ['record' => $new]));
    }

    public function test_finalized_view_accepts_valid_addendum_without_changing_original_entry(): void
    {
        [$company, $author, , , $entry] = $this->setupEntry();
        app(DentalClinicalEntryService::class)->finalize($company, $entry, $author);
        $page = Livewire::test(ViewClinicalEntry::class, ['record' => $entry->id])
            ->assertSuccessful()->assertActionHidden('edit')
            ->callAction('addendum', data: ['reason' => '', 'content' => ''])
            ->assertHasActionErrors(['reason' => 'required', 'content' => 'required']);
        $this->assertSame(0, $entry->addenda()->count());
        $page->unmountAction()->callAction('addendum', data: ['reason' => 'Complemento necessário', 'content' => 'Nova orientação para retorno'])
            ->assertHasNoActionErrors()->assertNotified('Adendo registrado')
            ->assertSee('Nova orientação para retorno')->assertSee('Complemento necessário')->assertSee($author->name);
        $this->assertSame('Avaliação anterior', $entry->fresh()->clinical_assessment);
        $this->assertSame('finalized', $entry->fresh()->status);
        $this->assertDatabaseHas('dental_clinical_entry_addenda', [
            'clinical_entry_id' => $entry->id, 'author_id' => $author->id, 'company_id' => $company->id,
        ]);
        $this->assertDatabaseHas('clinical_audit_events', ['entity_id' => $entry->addenda()->first()->id, 'action' => 'clinical_entry.addendum_created']);
    }

    public function test_missing_finalization_permission_hides_action_and_rolls_back_direct_service_call(): void
    {
        [$company, $author, , , $entry] = $this->setupEntry();
        $company->users()->updateExistingPivot($author->id, [
            'access_version' => CompanyPermission::ACCESS_VERSION,
            'permissions' => [CompanyPermission::ViewClinicalRecords->value, CompanyPermission::WriteClinicalRecords->value],
        ]);
        Livewire::test(EditClinicalEntry::class, ['record' => $entry->id])->assertActionHidden('finalize');
        try {
            app(DentalClinicalEntryService::class)->updateAndFinalize($company, $entry, $author, ['clinical_assessment' => 'Não autorizado']);
            $this->fail('Finalização deveria ser negada.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame('draft', $entry->fresh()->status);
        $this->assertSame('Avaliação anterior', $entry->fresh()->clinical_assessment);
        $this->assertDatabaseMissing('clinical_audit_events', ['entity_id' => $entry->id, 'action' => 'clinical_entry.updated']);
    }

    public function test_read_only_user_cannot_edit_finalize_or_add_addendum(): void
    {
        [$company, $author, , , $entry] = $this->setupEntry();
        app(DentalClinicalEntryService::class)->finalize($company, $entry, $author);
        $viewer = $this->createCompanyUser($company, role: CompanyRole::Dentist);
        $company->users()->updateExistingPivot($viewer->id, [
            'access_version' => CompanyPermission::ACCESS_VERSION,
            'permissions' => [CompanyPermission::ViewClinicalRecords->value],
        ]);
        $this->authenticateForAppTenant($viewer, $company);
        Livewire::test(ViewClinicalEntry::class, ['record' => $entry->id])
            ->assertSuccessful()->assertActionHidden('edit')->assertActionHidden('addendum');
        Livewire::test(EditClinicalEntry::class, ['record' => $entry->id])->assertForbidden();
    }

    public function test_another_author_cannot_finalize_draft(): void
    {
        [$company, , , , $entry] = $this->setupEntry();
        $other = $this->createCompanyUser($company, role: CompanyRole::Dentist);
        $this->authenticateForAppTenant($other, $company);
        Livewire::test(EditClinicalEntry::class, ['record' => $entry->id])->assertForbidden();
        try {
            app(DentalClinicalEntryService::class)->updateAndFinalize($company, $entry, $other, ['clinical_assessment' => 'Não autorizado']);
            $this->fail('Outro autor não pode finalizar.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame('draft', $entry->fresh()->status);
    }

    public function test_visualization_is_tenant_scoped_and_respects_related_patient_access(): void
    {
        [$company, , , , $entry] = $this->setupEntry();
        $viewer = $this->createCompanyUser($company, role: CompanyRole::Dentist);
        Professional::factory()->forCompany($company)->linkedToUser($viewer)->active()->create();
        app(DentalClinicSettingService::class)->getOrCreate($company)->update(['professional_record_scope' => 'related']);
        $this->authenticateForAppTenant($viewer, $company);
        Livewire::test(ViewClinicalEntry::class, ['record' => $entry->id])->assertForbidden();
        $this->assertDatabaseMissing('clinical_audit_events', ['user_id' => $viewer->id, 'action' => 'clinical_entry.viewed']);

        $otherCompany = $this->createCompany([
            'business_profile' => CompanyProfile::Clinic,
            'enabled_modules' => [CompanyModule::ClinicalRecords->value],
        ]);
        $otherUser = $this->createCompanyUser($otherCompany, role: CompanyRole::Dentist);
        $this->authenticateForAppTenant($otherUser, $otherCompany);
        $this->get(ClinicalEntryResource::getUrl('view', ['record' => $entry]))->assertNotFound();
    }

    public function test_finalization_reloads_locked_record_so_stale_draft_cannot_overwrite_finalized_content(): void
    {
        [$company, $author, $professional, $client, $entry] = $this->setupEntry();
        $stale = $entry->fresh();
        $service = app(DentalClinicalEntryService::class);
        $service->updateAndFinalize($company, $entry, $author, [
            'clinical_assessment' => 'Versão definitiva', 'professional_id' => 999999,
            'client_id' => 999999, 'company_id' => 999999, 'author_id' => 999999,
        ]);
        try {
            $service->updateAndFinalize($company, $stale, $author, ['clinical_assessment' => 'Sobrescrita']);
            $this->fail('Registro finalizado não pode ser sobrescrito.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
        $entry->refresh();
        $this->assertSame('Versão definitiva', $entry->clinical_assessment);
        $this->assertSame($professional->id, $entry->professional_id);
        $this->assertSame($client->id, $entry->client_id);
        $this->assertSame($author->id, $entry->author_id);
        $this->assertSame(1, ClinicalAuditEvent::where('entity_id', $entry->id)->where('action', 'clinical_entry.finalized')->count());
    }

    public function test_list_links_drafts_and_finalized_entries_to_view(): void
    {
        [$company, $author, $professional, $client, $draft] = $this->setupEntry();
        $service = app(DentalClinicalEntryService::class);
        $finalized = $service->createDraft($company, $client, $professional, $author, ['clinical_assessment' => 'Finalizada']);
        $service->finalize($company, $finalized, $author);
        $page = Livewire::test(ListClinicalEntries::class);
        $this->assertSame(ClinicalEntryResource::getUrl('view', ['record' => $draft]), $page->instance()->getTable()->getRecordUrl($draft));
        $this->assertSame(ClinicalEntryResource::getUrl('view', ['record' => $finalized]), $page->instance()->getTable()->getRecordUrl($finalized));
    }

    public function test_list_provides_explicit_view_links_and_only_allows_authorized_draft_editing(): void
    {
        [$company, $author, $professional, $client, $draft] = $this->setupEntry();
        $service = app(DentalClinicalEntryService::class);
        $finalized = $service->createDraft($company, $client, $professional, $author, ['clinical_assessment' => 'Finalizada']);
        $service->finalize($company, $finalized, $author);

        Livewire::test(ListClinicalEntries::class)
            ->assertActionVisible(TestAction::make('view')->table($draft))
            ->assertActionHasUrl(TestAction::make('view')->table($draft), ClinicalEntryResource::getUrl('view', ['record' => $draft]))
            ->assertActionVisible(TestAction::make('edit')->table($draft))
            ->assertActionHasUrl(TestAction::make('edit')->table($draft), ClinicalEntryResource::getUrl('edit', ['record' => $draft]))
            ->assertActionVisible(TestAction::make('view')->table($finalized))
            ->assertActionHidden(TestAction::make('edit')->table($finalized));

        $viewer = $this->createCompanyUser($company, role: CompanyRole::Dentist);
        $company->users()->updateExistingPivot($viewer->id, [
            'access_version' => CompanyPermission::ACCESS_VERSION,
            'permissions' => [CompanyPermission::ViewClinicalRecords->value],
        ]);
        $this->authenticateForAppTenant($viewer, $company);
        Livewire::test(ListClinicalEntries::class)
            ->assertActionVisible(TestAction::make('view')->table($draft))
            ->assertActionVisible(TestAction::make('view')->table($finalized))
            ->assertActionHidden(TestAction::make('edit')->table($draft))
            ->assertActionHidden(TestAction::make('edit')->table($finalized));
    }

    public function test_consultation_displays_complete_multiline_content_without_mutating_draft_or_finalized_record(): void
    {
        [$company, $author, , , $entry] = $this->setupEntry();
        $content = [
            'chief_complaint' => "Queixa completa\nSegundo parágrafo do relato",
            'clinical_assessment' => str_repeat('Avaliação detalhada. ', 60).'Fim da avaliação completa.',
            'procedure_performed' => 'Procedimento completo para consulta',
            'materials_medications' => "Material utilizado\nMedicamento utilizado",
            'complications' => 'Intercorrência completa para consulta',
            'guidance' => '<script>alert("texto clínico")</script>',
            'next_steps' => "Primeiro passo\nSegundo passo",
            'recommended_return_at' => '2027-01-10',
        ];
        $service = app(DentalClinicalEntryService::class);
        $service->updateDraft($company, $entry, $author, $content);

        foreach (['draft', 'finalized'] as $status) {
            if ($status === 'finalized') {
                $service->finalize($company, $entry, $author);
            }
            $snapshot = $entry->fresh()->getRawOriginal();
            $auditCount = ClinicalAuditEvent::where('entity_id', $entry->id)->count();
            $response = $this->get(ClinicalEntryResource::getUrl('view', ['record' => $entry]))->assertOk();
            foreach (array_diff_key($content, ['recommended_return_at' => true]) as $text) {
                $response->assertSee($text);
            }
            $response->assertSee('10/01/2027')
                ->assertSee('white-space: pre-wrap; overflow-wrap: anywhere;', escape: false)
                ->assertDontSee($content['guidance'], escape: false)
                ->assertDontSee('data.clinical_assessment', escape: false);
            $this->assertSame($snapshot, $entry->fresh()->getRawOriginal());
            $this->assertSame($auditCount + 1, ClinicalAuditEvent::where('entity_id', $entry->id)->count());
        }
    }

    public function test_dental_fields_are_only_displayed_for_dental_profile(): void
    {
        [$company, $author, , , $entry] = $this->setupEntry();
        $company->update(['business_profile' => CompanyProfile::DentalClinic]);
        app(DentalClinicalEntryService::class)->updateDraft($company, $entry, $author, [
            'teeth' => ['11', '12'], 'anesthetic' => 'Anestésico específico para consulta',
        ]);
        $this->get(ClinicalEntryResource::getUrl('view', ['record' => $entry]))->assertOk()
            ->assertSee('Dentes envolvidos')->assertSee('Anestésico específico para consulta');

        $company->update(['business_profile' => CompanyProfile::Clinic]);
        $this->get(ClinicalEntryResource::getUrl('view', ['record' => $entry]))->assertOk()
            ->assertDontSee('Dentes envolvidos')->assertDontSee('Anestésico específico para consulta');
    }
}
