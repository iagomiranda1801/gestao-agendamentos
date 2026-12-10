<?php

namespace App\Filament\App\Resources\Appointments\Pages;

use App\Enums\CompanyModule;
use App\Filament\App\Resources\Appointments\AppointmentResource;
use App\Filament\App\Resources\Pages\CreateRecord;
use App\Filament\App\Support\AppointmentSchedulingForm;
use App\Models\Client;
use App\Models\Company;
use App\Models\Professional;
use App\Models\TattooAiConversation;
use App\Models\TattooRequest;
use App\Services\Company\CompanyModuleService;
use App\Services\Scheduling\AppointmentService;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

class CreateAppointment extends CreateRecord
{
    private const APPOINTMENT_GUIDE = 'novo-agendamento';

    protected static string $resource = AppointmentResource::class;

    protected string $view = 'filament.app.resources.appointments.create-appointment';

    public ?int $tattooRequestId = null;

    #[Locked]
    public bool $appointmentGuideActive = false;

    public static function canGuideAppointment(): bool
    {
        $company = Filament::getTenant();

        return $company instanceof Company
            && app(CompanyModuleService::class)->hasModule($company, CompanyModule::AiAssistant)
            && AppointmentResource::canViewAny()
            && AppointmentResource::canCreate();
    }

    public static function appointmentGuideUrl(): string
    {
        return AppointmentResource::getUrl('create', ['guia' => self::APPOINTMENT_GUIDE]);
    }

    public function mount(): void
    {
        parent::mount();

        $this->appointmentGuideActive = request()->query('guia') === self::APPOINTMENT_GUIDE && static::canGuideAppointment();

        if ($date = request()->query('date')) {
            $this->form->fill(array_merge($this->data ?? [], [
                'appointment_date' => $date,
                'appointment_time' => request()->query('time'),
            ]));
        }

        if ($requestId = request()->query('tattoo_request')) {
            $tattooRequest = TattooRequest::query()
                ->where('company_id', Filament::getTenant()?->getKey())
                ->where('status', 'accepted')
                ->findOrFail($requestId);
            $this->assertTattooDepositConfirmed($tattooRequest);
            $this->tattooRequestId = $tattooRequest->getKey();
            $this->form->fill(array_merge($this->data ?? [], [
                'client_id' => $tattooRequest->client_id,
                'professional_id' => $tattooRequest->professional_id,
                'service_selection_mode' => 'to_be_defined',
                'is_tattoo' => true,
                'duration_minutes_snapshot' => $tattooRequest->quotes()->latest('version')->value('minutes_per_session') ?: 60,
                'internal_notes' => 'Pedido de tatuagem #'.$tattooRequest->getKey().': '.$tattooRequest->description,
            ]));
        }
    }

    public function hydrate(): void
    {
        parent::hydrate();

        if ($this->appointmentGuideActive && ! static::canGuideAppointment()) {
            $this->closeAppointmentGuide();
        }
    }

    public function startAppointmentGuide(): void
    {
        abort_unless(static::canGuideAppointment(), 403);

        $this->appointmentGuideActive = true;
    }

    public function closeAppointmentGuide(): void
    {
        $this->appointmentGuideActive = false;
        $this->dispatch('appointment-guide-closed');
    }

    #[Computed]
    public function appointmentGuideStep(): ?string
    {
        if (! $this->appointmentGuideActive) {
            return null;
        }

        $data = $this->data ?? [];
        $hasService = ($data['service_selection_mode'] ?? null) !== 'to_be_defined' && filled($data['service_id'] ?? null);

        return match (true) {
            blank($data['client_id'] ?? null) => 'client',
            blank($data['professional_id'] ?? null), ! $hasService && blank($data['duration_minutes_snapshot'] ?? null) => 'service',
            blank($data['appointment_date'] ?? null), blank($data['appointment_time'] ?? null) => 'time',
            default => 'review',
        };
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return $this->appointmentGuideActive
            ? 'Guia concluído. Agendamento criado.'
            : parent::getCreatedNotificationTitle();
    }

    protected function afterCreate(): void
    {
        if ($requestId = $this->tattooRequestId) {
            TattooRequest::query()
                ->where('company_id', Filament::getTenant()?->getKey())
                ->where('status', 'accepted')
                ->where('client_id', $this->getRecord()->client_id)
                ->whereNull('appointment_id')
                ->whereKey($requestId)
                ->update(['appointment_id' => $this->getRecord()->getKey(), 'status' => 'booked']);
        }
    }

    protected function handleRecordCreation(array $data): Model
    {
        /** @var Company $company */
        $company = Filament::getTenant();

        $client = Client::query()->findOrFail($data['client_id']);
        $professional = Professional::query()->findOrFail($data['professional_id']);

        if ($this->tattooRequestId !== null) {
            $data['is_tattoo'] = true;
            $tattooRequest = TattooRequest::query()->where('company_id', $company->getKey())
                ->where('status', 'accepted')->whereNull('appointment_id')->findOrFail($this->tattooRequestId);
            $this->assertTattooDepositConfirmed($tattooRequest);
            if ((int) $tattooRequest->client_id !== (int) $client->getKey()
                || ($tattooRequest->professional_id !== null && (int) $tattooRequest->professional_id !== (int) $professional->getKey())) {
                throw ValidationException::withMessages(['client_id' => 'O cliente ou tatuador não corresponde ao orçamento aceito.']);
            }
        }

        try {
            return app(AppointmentService::class)->createFromSelection(
                $company,
                auth()->user(),
                $data,
            );
        } catch (ValidationException $exception) {
            $this->hasNotifiedValidationError = true;
            AppointmentSchedulingForm::notifyAndRethrow($exception, $this->form->getStatePath());
        }
    }

    protected function assertTattooDepositConfirmed(TattooRequest $request): void
    {
        if (! TattooAiConversation::query()->where('tattoo_request_id', $request->id)->exists()) {
            return;
        }
        $deposit = $request->quotes()->latest('version')->value('deposit_amount');
        if ((float) $deposit > 0 && ! $request->receipts()->where('payment_status', 'confirmed')->exists()) {
            throw ValidationException::withMessages(['tattoo_request' => 'Confirme o sinal antes de agendar este pedido.']);
        }
    }
}
