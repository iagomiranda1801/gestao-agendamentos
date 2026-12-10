@php
    use App\Support\CompanyTerminology;
    use Filament\Support\Icons\Heroicon;

    $guideStep = $this->appointmentGuideStep;
@endphp

<x-filament-panels::page>
    <div
        x-data
        x-on:appointment-guide-closed.window="
            const url = new URL(window.location.href);
            if (url.searchParams.get('guia') === 'novo-agendamento') {
                url.searchParams.delete('guia');
                window.history.replaceState(window.history.state, '', url);
            }
        "
        @if ($guideStep !== null)
            data-appointment-guide-step="{{ $guideStep }}"
        @endif
        class="space-y-4"
    >
        @if ($guideStep !== null)
            @php
                $clientLabel = CompanyTerminology::client(capitalized: false);
                $professionalLabel = CompanyTerminology::professional();

                [$number, $heading, $instruction, $target, $jumpLabel] = match ($guideStep) {
                    'client' => [1, "Selecione o {$clientLabel}", 'Busque pelo nome. Se precisar cadastrar na hora, use o botão de adicionar ao lado do campo, quando disponível.', 'client', 'Ver campo'],
                    'service' => [2, 'Escolha o serviço e quem atende', "Selecione o serviço e preencha o campo {$professionalLabel}. Se preferir definir o procedimento no atendimento, informe a duração prevista.", 'service', 'Ver campos'],
                    'time' => [3, 'Informe a data e a hora', 'Preencha Data e Hora inicial. Confira a Hora final calculada pelo sistema.', 'time', 'Ver data e hora'],
                    'review' => [4, 'Revise e crie o agendamento', 'Confira os dados e escolha se deseja enviar a confirmação por WhatsApp. Se houver sobreposição, ajuste o horário ou informe o motivo do encaixe. Depois, clique em Criar.', 'review', 'Ver confirmação'],
                };
            @endphp

            @include('filament.app.resources.partials.form-guide', [
                'guideLabel' => 'Guia de agendamento',
                'targetId' => 'appointment-guide-'.$target,
                'closeAction' => 'closeAppointmentGuide',
            ])
        @elseif ($this::canGuideAppointment())
            <div class="flex justify-end">
                <x-filament::button
                    type="button"
                    size="sm"
                    color="gray"
                    outlined
                    :icon="Heroicon::OutlinedAcademicCap"
                    wire:click="startAppointmentGuide"
                >Me guie na tela</x-filament::button>
            </div>
        @endif

        {{ $this->content }}
    </div>
</x-filament-panels::page>
