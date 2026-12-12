<?php

namespace Tests\Feature\Clients;

use App\Enums\CompanyModule;
use App\Enums\CompanyProfile;
use App\Enums\CompanyRole;
use App\Filament\App\Resources\Clients\ClientResource;
use App\Filament\App\Resources\Clients\Pages\CreateClient;
use App\Filament\App\Resources\Clients\Pages\ListClients;
use App\Filament\App\Resources\Clients\Pages\ViewPatientRecord;
use App\Models\Client;
use App\Policies\ClientPolicy;
use App\Services\Client\ClientService;
use App\Support\Segment;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ClientResourceTest extends TestCase
{
    public function test_client_guide_highlights_the_fields_and_creates_the_client_after_validation(): void
    {
        $company = $this->createCompany([
            'business_profile' => CompanyProfile::Salon,
            'enabled_modules' => ['scheduling', 'usage_guides'],
        ]);
        $this->authenticateForAppTenant($this->createCompanyUser($company), $company);
        Filament::setCurrentPanel(Segment::panelId('salon'));

        Livewire::test(ListClients::class)
            ->assertActionVisible('clientGuide')
            ->assertActionHasUrl('clientGuide', CreateClient::clientGuideUrl());

        $page = Livewire::withQueryParams(['guia' => 'novo-cliente'])
            ->test(CreateClient::class)
            ->assertSee('Passo 1 de 4')
            ->assertSeeHtml('href="#client-guide-contact"')
            ->fillForm(['name' => 'Ana Guia'])
            ->assertSee('Passo 1 de 4')
            ->fillForm(['phone' => '(11) 99999-1280'])
            ->assertSee('Passo 2 de 4')
            ->assertSeeHtml('href="#client-guide-details"')
            ->fillForm(['email' => 'invalido'])
            ->call('advanceClientGuide')
            ->assertSee('Passo 3 de 4')
            ->assertSeeHtml('href="#client-guide-preferences"')
            ->fillForm(['whatsapp_confirmation_opt_in' => false, 'whatsapp_marketing_opt_in' => true])
            ->call('advanceClientGuide')
            ->assertSee('Passo 4 de 4')
            ->assertSeeHtml('id="client-guide-review"')
            ->call('create')
            ->assertHasFormErrors(['email' => 'email'])
            ->assertSee('Passo 4 de 4');
        $this->assertDatabaseEmpty('clients');

        $page->fillForm(['email' => null])
            ->call('create')
            ->assertHasNoFormErrors();

        $client = Client::query()->sole();
        $this->assertSame($company->id, $client->company_id);
        $this->assertSame('Ana Guia', $client->name);
        $this->assertSame('11999991280', $client->phone_normalized);
        $this->assertFalse($client->whatsapp_confirmation_opt_in);
        $this->assertTrue($client->whatsapp_marketing_opt_in);
        $this->assertNull($client->birth_date);
        $this->assertContains('Guia concluído. Cadastro criado.', array_column(session()->get('filament.notifications', []), 'title'));
    }

    public function test_closing_the_client_guide_preserves_the_form_and_the_guide_requires_the_assistant_module(): void
    {
        $company = $this->createCompany(['enabled_modules' => ['scheduling', 'usage_guides']]);
        $admin = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($admin, $company);

        Livewire::test(CreateClient::class)
            ->fillForm(['name' => 'Cadastro em andamento', 'phone' => '11999991281'])
            ->call('startClientGuide')
            ->assertSee('Passo 2 de 4')
            ->call('closeClientGuide')
            ->assertDontSee('Passo 2 de 4')
            ->assertFormSet(['name' => 'Cadastro em andamento', 'phone' => '11999991281']);

        $company->update(['enabled_modules' => ['scheduling']]);
        $this->authenticateForAppTenant($admin, $company->refresh());
        Livewire::withQueryParams(['guia' => 'novo-cliente'])
            ->test(CreateClient::class)
            ->assertDontSee('Me guie na tela')
            ->call('startClientGuide')
            ->assertForbidden();
    }

    public function test_company_admin_can_list_clients(): void
    {
        $company = $this->createCompany(['slug' => 'estudio-ana']);
        $admin = $this->createCompanyUser($company);
        Client::factory()->forCompany($company)->create(['name' => 'Maria']);

        $this->authenticateForAppTenant($admin, $company);

        Livewire::test(ListClients::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords(Client::where('company_id', $company->id)->get());
    }

    public function test_manager_can_list_clients(): void
    {
        $company = $this->createCompany(['slug' => 'estudio-ana']);
        $manager = $this->createCompanyUser($company, role: CompanyRole::Manager);

        $this->authenticateForAppTenant($manager, $company);

        Livewire::test(ListClients::class)->assertSuccessful();
    }

    public function test_employee_cannot_access_client_resource(): void
    {
        $company = $this->createCompany(['slug' => 'estudio-ana']);
        $employee = $this->createCompanyUser($company, role: CompanyRole::Employee);

        $this->authenticateForAppTenant($employee, $company);

        Livewire::test(ListClients::class)->assertForbidden();
    }

    public function test_created_client_receives_current_company_id(): void
    {
        $company = $this->createCompany(['slug' => 'estudio-ana']);

        $client = app(ClientService::class)->create($company, [
            'name' => 'Maria',
            'phone' => '(34) 99999-0001',
            'is_active' => true,
        ]);

        $this->assertSame($company->id, $client->company_id);
    }

    public function test_manipulated_company_id_is_ignored_on_create(): void
    {
        $company = $this->createCompany(['slug' => 'estudio-ana']);
        $otherCompany = $this->createCompany(['slug' => 'outra']);

        $client = app(ClientService::class)->create($company, [
            'name' => 'Maria',
            'phone' => '(34) 99999-0001',
            'company_id' => $otherCompany->id,
            'is_active' => true,
        ]);

        $this->assertSame($company->id, $client->company_id);
    }

    public function test_client_from_other_company_is_not_listed(): void
    {
        $company = $this->createCompany(['slug' => 'estudio-ana']);
        $otherCompany = $this->createCompany(['slug' => 'outra']);
        $admin = $this->createCompanyUser($company);

        $visible = Client::factory()->forCompany($company)->create(['name' => 'Visivel']);
        $hidden = Client::factory()->forCompany($otherCompany)->create(['name' => 'Oculto']);

        $this->authenticateForAppTenant($admin, $company);

        Livewire::test(ListClients::class)->assertSuccessful();

        $records = ClientResource::getEloquentQuery()->get();

        $this->assertTrue($records->contains('id', $visible->id));
        $this->assertFalse($records->contains('id', $hidden->id));
    }

    public function test_client_from_other_company_cannot_be_opened_for_edit(): void
    {
        $company = $this->createCompany(['slug' => 'estudio-ana']);
        $otherCompany = $this->createCompany(['slug' => 'outra']);
        $admin = $this->createCompanyUser($company);
        $foreignClient = Client::factory()->forCompany($otherCompany)->create();

        $this->actingAs($admin)
            ->get(ClientResource::getUrl('edit', [
                'tenant' => $company,
                'record' => $foreignClient,
            ], panel: 'app', tenant: $company))
            ->assertNotFound();
    }

    public function test_client_from_other_company_cannot_be_updated(): void
    {
        $company = $this->createCompany(['slug' => 'estudio-ana']);
        $otherCompany = $this->createCompany(['slug' => 'outra']);
        $foreignClient = Client::factory()->forCompany($otherCompany)->create(['name' => 'Original']);

        $this->expectException(HttpException::class);

        app(ClientService::class)->update($company, $foreignClient, [
            'name' => 'Alterado',
            'phone' => '(34) 99999-0001',
        ]);
    }

    public function test_phone_is_normalized_on_create(): void
    {
        $company = $this->createCompany();

        $client = app(ClientService::class)->create($company, [
            'name' => 'Maria',
            'phone' => '(34) 99999-0001',
            'is_active' => true,
        ]);

        $this->assertSame('34999990001', $client->phone_normalized);
    }

    public function test_duplicate_document_in_same_company_is_prevented(): void
    {
        $company = $this->createCompany();

        Client::factory()->forCompany($company)->create(['document' => '12345678900']);

        $this->expectException(ValidationException::class);

        app(ClientService::class)->create($company, [
            'name' => 'Outro Cliente',
            'phone' => '(34) 99999-0002',
            'document' => '12345678900',
            'is_active' => true,
        ]);
    }

    public function test_same_document_can_exist_in_different_companies(): void
    {
        $companyA = $this->createCompany();
        $companyB = $this->createCompany();

        app(ClientService::class)->create($companyA, [
            'name' => 'Cliente A',
            'phone' => '(34) 99999-0001',
            'document' => '12345678900',
            'is_active' => true,
        ]);

        $clientB = app(ClientService::class)->create($companyB, [
            'name' => 'Cliente B',
            'phone' => '(34) 99999-0002',
            'document' => '12345678900',
            'is_active' => true,
        ]);

        $this->assertSame('12345678900', $clientB->document);
    }

    public function test_client_can_be_deactivated(): void
    {
        $company = $this->createCompany();
        $client = Client::factory()->forCompany($company)->create(['is_active' => true]);

        app(ClientService::class)->changeStatus($company, $client, false);

        $this->assertFalse($client->fresh()->is_active);
    }

    public function test_client_resource_has_no_delete_action(): void
    {
        $this->assertFalse((new ClientPolicy)->delete(
            $this->createCompanyUser($this->createCompany()),
            Client::factory()->make(),
        ));
    }

    public function test_inactive_company_prevents_client_resource_access(): void
    {
        $company = $this->createCompany(['slug' => 'inativa', 'is_active' => false]);
        $admin = $this->createCompanyUser($company);

        $this->actingAs($admin)
            ->get('/app/empresa/'.$company->slug.'/clientes')
            ->assertForbidden();
    }

    public function test_inactive_membership_prevents_client_resource_access(): void
    {
        $company = $this->createCompany(['slug' => 'estudio-ana']);
        $admin = $this->createCompanyUser($company, isActive: false);

        $this->actingAs($admin)
            ->get('/app/empresa/'.$company->slug.'/clientes')
            ->assertForbidden();
    }

    public function test_search_does_not_return_clients_from_other_company(): void
    {
        $company = $this->createCompany(['slug' => 'estudio-ana']);
        $otherCompany = $this->createCompany(['slug' => 'outra']);
        $admin = $this->createCompanyUser($company);

        Client::factory()->forCompany($company)->create(['name' => 'Maria Visivel']);
        Client::factory()->forCompany($otherCompany)->create(['name' => 'Maria Oculta']);

        $this->authenticateForAppTenant($admin, $company);

        Livewire::test(ListClients::class)
            ->searchTable('Maria')
            ->assertSuccessful()
            ->assertCanSeeTableRecords(
                Client::query()->where('company_id', $company->id)->where('name', 'Maria Visivel')->get()
            );

        $this->assertFalse(
            ClientResource::getEloquentQuery()
                ->where('company_id', $otherCompany->id)
                ->where('name', 'like', '%Maria%')
                ->exists()
        );
    }

    public function test_car_wash_cannot_open_dental_patient_record(): void
    {
        $company = $this->createCompany([
            'slug' => 'lava-jato-ana',
            'business_profile' => CompanyProfile::CarWash,
        ]);
        $admin = $this->createCompanyUser($company);
        $client = Client::factory()->forCompany($company)->create(['name' => 'Joao']);

        $this->authenticateForAppTenant($admin, $company);

        Livewire::test(ViewPatientRecord::class, ['record' => $client->getKey()])
            ->assertForbidden();

        $this->get(ClientResource::getUrl('view', ['record' => $client], tenant: $company))
            ->assertForbidden();
    }

    public function test_car_wash_create_client_redirects_to_edit_not_patient_record(): void
    {
        $company = $this->createCompany([
            'slug' => 'lava-jato-create',
            'business_profile' => CompanyProfile::CarWash,
        ]);
        $admin = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($admin, $company);

        $component = Livewire::test(CreateClient::class)
            ->fillForm([
                'name' => 'Cliente Lava Jato',
                'phone' => '(34) 99999-0001',
                'is_active' => true,
            ])
            ->call('create');

        $client = Client::query()->where('company_id', $company->id)->firstOrFail();

        $component->assertRedirect(ClientResource::getUrl('edit', ['record' => $client], tenant: $company));
        $component->assertDontSee('Nova anamnese');
        $component->assertDontSee('Prontuário');
    }

    public function test_dental_clinic_can_open_patient_record_after_create(): void
    {
        $company = $this->createCompany([
            'slug' => 'clinica-dental',
            'business_profile' => CompanyProfile::DentalClinic,
            'enabled_modules' => [
                CompanyModule::Scheduling->value,
                CompanyModule::ClinicalRecords->value,
                CompanyModule::Finance->value,
            ],
        ]);
        $admin = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($admin, $company);

        $component = Livewire::test(CreateClient::class)
            ->fillForm([
                'name' => 'Maria Paciente',
                'phone' => '(34) 99999-0001',
                'is_active' => true,
            ])
            ->call('create');

        $patient = Client::query()->where('company_id', $company->id)->firstOrFail();

        $component->assertRedirect(ClientResource::getUrl('view', ['record' => $patient], tenant: $company));

        Livewire::test(ViewPatientRecord::class, ['record' => $patient->getKey()])
            ->assertSuccessful()
            ->assertSee('Resumo do paciente')
            ->assertSee('Prontuário');
    }
}
