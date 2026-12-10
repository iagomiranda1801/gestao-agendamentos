<?php

namespace Tests\Feature\Filament;

use App\Enums\CompanyModule;
use App\Enums\CompanyProfile;
use App\Filament\App\Pages\CalendarPage;
use App\Filament\App\Resources\Appointments\AppointmentResource;
use App\Filament\App\Resources\Appointments\Pages\CreateAppointment;
use App\Models\Appointment;
use App\Support\Segment;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Concerns\CreatesSchedulingFixtures;
use Tests\TestCase;

class AppointmentCreateValidationTest extends TestCase
{
    use CreatesSchedulingFixtures;

    public function test_appointment_guide_follows_the_salon_form_and_completes_only_after_a_valid_save(): void
    {
        $company = $this->createSchedulingCompany([
            'business_profile' => CompanyProfile::Salon,
            'enabled_modules' => [CompanyModule::Scheduling->value, CompanyModule::AiAssistant->value],
        ]);
        $setup = $this->createBookableSetup($company);
        $this->authenticateForAppTenant($setup['admin'], $company);
        Filament::setCurrentPanel(Segment::panelId('salon'));
        $this->withoutVite();

        Livewire::test(CalendarPage::class)
            ->assertActionVisible('appointmentGuide')
            ->assertActionHasUrl('appointmentGuide', CreateAppointment::appointmentGuideUrl());

        $page = Livewire::withQueryParams(['guia' => 'novo-agendamento'])
            ->test(CreateAppointment::class)
            ->assertSee('Passo 1 de 4')
            ->assertSeeHtml('id="appointment-guide-client"')
            ->fillForm(['client_id' => $setup['client']->getKey()])
            ->assertSee('Passo 2 de 4')
            ->assertSeeHtml('id="appointment-guide-service"')
            ->fillForm([
                'service_id' => $setup['service']->getKey(),
                'professional_id' => $setup['professional']->getKey(),
            ])
            ->assertSee('Passo 3 de 4')
            ->assertSeeHtml('id="appointment-guide-time"')
            ->fillForm([
                'appointment_date' => $setup['localStart']->toDateString(),
                'appointment_time' => '09:10',
                'send_whatsapp_confirmation' => false,
            ])
            ->assertSee('Passo 4 de 4')
            ->assertSeeHtml('id="appointment-guide-review"')
            ->call('create')
            ->assertHasFormErrors(['appointment_time'])
            ->assertSee('Passo 4 de 4');
        $this->assertDatabaseEmpty('appointments');

        $page->fillForm(['appointment_time' => $setup['localStart']->format('H:i')])
            ->assertSet('appointmentGuideActive', true)
            ->call('create')
            ->assertHasNoFormErrors();

        $appointment = Appointment::query()->sole();
        $this->assertSame($company->id, $appointment->company_id);
        $this->assertSame($setup['client']->id, $appointment->client_id);
        $page->assertRedirect(AppointmentResource::getUrl('view', ['record' => $appointment]));
        $this->assertContains('Guia concluído. Agendamento criado.', array_column(session()->get('filament.notifications', []), 'title'));
    }

    public function test_appointment_guide_can_be_closed_without_changing_the_form_and_requires_the_module(): void
    {
        $company = $this->createSchedulingCompany([
            'enabled_modules' => [CompanyModule::Scheduling->value, CompanyModule::AiAssistant->value],
        ]);
        $setup = $this->createBookableSetup($company);
        $this->authenticateForAppTenant($setup['admin'], $company);

        Livewire::test(CreateAppointment::class)
            ->fillForm(['client_id' => $setup['client']->getKey()])
            ->call('startAppointmentGuide')
            ->assertSee('Passo 2 de 4')
            ->fillForm([
                'service_selection_mode' => 'to_be_defined',
                'professional_id' => $setup['professional']->getKey(),
            ])
            ->assertSee('Passo 2 de 4')
            ->fillForm(['duration_minutes_snapshot' => 60])
            ->assertSee('Passo 3 de 4')
            ->call('closeAppointmentGuide')
            ->assertDontSee('Passo 3 de 4')
            ->assertFormSet(['client_id' => $setup['client']->getKey(), 'duration_minutes_snapshot' => 60]);

        $company->update(['enabled_modules' => [CompanyModule::Scheduling->value]]);
        $this->authenticateForAppTenant($setup['admin'], $company->refresh());

        Livewire::withQueryParams(['guia' => 'novo-agendamento'])
            ->test(CreateAppointment::class)
            ->assertDontSee('Me guie na tela')
            ->call('startAppointmentGuide')
            ->assertForbidden();
    }

    public function test_calendar_create_shows_error_for_unaligned_time(): void
    {
        $setup = $this->createBookableSetup();
        $this->authenticateForAppTenant($setup['admin'], $setup['company']);

        $date = $setup['localStart']->toDateString();

        Livewire::test(CalendarPage::class)
            ->callAction('createFromSelection', [
                'client_id' => $setup['client']->getKey(),
                'service_id' => $setup['service']->getKey(),
                'professional_id' => $setup['professional']->getKey(),
                'appointment_date' => $date,
                'appointment_time' => '09:10',
            ])
            ->assertHasActionErrors(['appointment_time'])
            ->assertNotified('Não foi possível agendar');

        $this->assertSame(0, Appointment::query()->count());
    }

    public function test_calendar_create_succeeds_for_aligned_time(): void
    {
        $setup = $this->createBookableSetup();
        $this->authenticateForAppTenant($setup['admin'], $setup['company']);

        Livewire::test(CalendarPage::class)
            ->callAction('createFromSelection', [
                'client_id' => $setup['client']->getKey(),
                'service_id' => $setup['service']->getKey(),
                'professional_id' => $setup['professional']->getKey(),
                'appointment_date' => $setup['localStart']->toDateString(),
                'appointment_time' => $setup['localStart']->format('H:i'),
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Agendamento criado');

        $this->assertSame(1, Appointment::query()->count());
    }

    public function test_listing_create_shows_error_for_unaligned_time(): void
    {
        $setup = $this->createBookableSetup();
        $this->authenticateForAppTenant($setup['admin'], $setup['company']);

        Livewire::test(CreateAppointment::class)
            ->fillForm([
                'client_id' => $setup['client']->getKey(),
                'service_selection_mode' => 'defined',
                'service_id' => $setup['service']->getKey(),
                'professional_id' => $setup['professional']->getKey(),
                'appointment_date' => $setup['localStart']->toDateString(),
                'appointment_time' => '09:10',
            ])
            ->call('create')
            ->assertHasFormErrors(['appointment_time'])
            ->assertNotified('Não foi possível agendar');

        $this->assertSame(0, Appointment::query()->count());
    }

    public function test_listing_create_succeeds_for_aligned_time(): void
    {
        $setup = $this->createBookableSetup();
        $this->authenticateForAppTenant($setup['admin'], $setup['company']);

        Livewire::test(CreateAppointment::class)
            ->fillForm([
                'client_id' => $setup['client']->getKey(),
                'service_selection_mode' => 'defined',
                'service_id' => $setup['service']->getKey(),
                'professional_id' => $setup['professional']->getKey(),
                'appointment_date' => $setup['localStart']->toDateString(),
                'appointment_time' => $setup['localStart']->format('H:i'),
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $this->assertSame(1, Appointment::query()->count());
    }
}
