<?php

namespace Tests\Feature\Clients;

use App\Enums\CompanyPermission;
use App\Enums\CompanyRole;
use App\Filament\App\Resources\Clients\ClientResource;
use App\Filament\App\Resources\Clients\Pages\ViewClientHistory;
use App\Filament\App\Resources\Clients\RelationManagers\ClientAttendancesRelationManager;
use App\Filament\App\Resources\Clients\RelationManagers\ClientUnconvertedAppointmentsRelationManager;
use App\Models\Appointment;
use App\Models\Attendance;
use App\Models\Client;
use App\Models\Professional;
use Livewire\Livewire;
use Tests\Concerns\CreatesSchedulingFixtures;
use Tests\TestCase;

class ClientHistoryTest extends TestCase
{
    use CreatesSchedulingFixtures;

    public function test_client_history_lists_attendances_and_past_appointments_without_duplication(): void
    {
        $setup = $this->createBookableSetup();
        $company = $setup['company'];
        $client = $setup['client'];
        $otherClient = Client::factory()->forCompany($company)->create();
        $appointments = Appointment::factory()->forCompany($company)->state([
            'client_id' => $client->id,
            'professional_id' => $setup['professional']->id,
            'service_id' => $setup['service']->id,
            'created_by' => $setup['admin']->id,
            'start_at' => now()->subDay(),
            'end_at' => now()->subDay()->addHour(),
        ]);
        $completed = $appointments->completed()->create();
        $attendance = Attendance::factory()->forAppointment($completed)->create(['completed_by' => $setup['admin']->id]);
        $missed = $appointments->noShow()->create();
        $unconverted = $appointments->confirmed()->create();
        $future = ['start_at' => now()->addDay(), 'end_at' => now()->addDay()->addHour()];
        $cancelled = $appointments->cancelled()->create($future);
        $upcoming = $appointments->confirmed()->create($future);
        $otherAppointment = $appointments->completed()->create(['client_id' => $otherClient->id]);
        $otherAttendance = Attendance::factory()->forAppointment($otherAppointment)->create(['completed_by' => $setup['admin']->id]);
        $otherMissed = $appointments->noShow()->create(['client_id' => $otherClient->id]);

        $this->authenticateForAppTenant($setup['admin'], $company);

        $url = ClientResource::getUrl('history', ['record' => $client]);
        $this->get(ClientResource::getUrl())->assertOk()->assertSee($url, escape: false);
        $this->get(ClientResource::getUrl('edit', ['record' => $client]))->assertOk()->assertSee($url, escape: false);
        $this->get($url)->assertOk()
            ->assertSee('Histórico de '.$client->name)
            ->assertSee('Atendimentos')
            ->assertSee('Agendamentos sem atendimento');

        $relation = ['ownerRecord' => $client, 'pageClass' => ViewClientHistory::class];
        Livewire::test(ClientAttendancesRelationManager::class, $relation)
            ->assertCanSeeTableRecords([$attendance])
            ->assertCanNotSeeTableRecords([$otherAttendance]);
        Livewire::test(ClientUnconvertedAppointmentsRelationManager::class, $relation)
            ->assertCanSeeTableRecords([$missed, $unconverted, $cancelled])
            ->assertCanNotSeeTableRecords([$completed, $upcoming, $otherMissed])
            ->assertSee('Não compareceu')
            ->assertSee('Cancelado');
    }

    public function test_history_respects_permissions_and_professional_scope(): void
    {
        $setup = $this->createBookableSetup();
        $company = $setup['company'];
        $client = $setup['client'];
        $otherProfessional = Professional::factory()->forCompany($company)->create();
        $user = $this->createCompanyUser($company, role: CompanyRole::Employee);
        $setup['professional']->update(['user_id' => $user->id]);
        $company->users()->updateExistingPivot($user->id, [
            'access_version' => CompanyPermission::ACCESS_VERSION,
            'permissions' => [CompanyPermission::ViewClients->value, CompanyPermission::ViewAppointments->value],
            'agenda_scope' => 'own',
        ]);
        $appointments = Appointment::factory()->forCompany($company)->state([
            'client_id' => $client->id,
            'professional_id' => $setup['professional']->id,
            'service_id' => $setup['service']->id,
            'created_by' => $setup['admin']->id,
            'start_at' => now()->subDay(),
            'end_at' => now()->subDay()->addHour(),
        ]);
        $visible = $appointments->noShow()->create();
        $hidden = $appointments->noShow()->create(['professional_id' => $otherProfessional->id]);
        $hiddenCompleted = $appointments->completed()->create(['professional_id' => $otherProfessional->id]);
        $hiddenAttendance = Attendance::factory()->forAppointment($hiddenCompleted)->create(['completed_by' => $setup['admin']->id]);
        $foreignClient = Client::factory()->create();
        $this->authenticateForAppTenant($user, $company);

        $url = ClientResource::getUrl('history', ['record' => $client]);
        $this->get($url)->assertOk();
        $this->get(ClientResource::getUrl('history', ['record' => $foreignClient]))->assertNotFound();
        $relation = ['ownerRecord' => $client, 'pageClass' => ViewClientHistory::class];
        Livewire::test(ClientUnconvertedAppointmentsRelationManager::class, $relation)
            ->assertCanSeeTableRecords([$visible])
            ->assertCanNotSeeTableRecords([$hidden]);
        Livewire::test(ClientAttendancesRelationManager::class, $relation)
            ->assertCanNotSeeTableRecords([$hiddenAttendance]);

        $company->users()->updateExistingPivot($user->id, [
            'permissions' => [CompanyPermission::ViewClients->value],
        ]);
        $this->authenticateForAppTenant($user->fresh(), $company);
        $this->get(ClientResource::getUrl())->assertOk()->assertDontSee($url, escape: false);
        $this->get($url)->assertForbidden();
    }
}
