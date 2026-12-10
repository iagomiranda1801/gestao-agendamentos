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

            <aside
                aria-label="Guia de agendamento"
                class="z-10 rounded-2xl border border-primary-200 bg-white px-4 py-3 shadow-sm lg:sticky lg:top-16 dark:border-primary-800 dark:bg-gray-900"
            >
                <div class="flex flex-wrap items-center justify-between gap-2.5">
                    <div class="min-w-0 space-y-0.5" role="status" aria-atomic="true">
                        <p class="text-xs font-medium text-primary-700 dark:text-primary-400">Me guie na tela · Passo {{ $number }} de 4</p>
                        <h2 class="text-base font-semibold">{{ $heading }}</h2>
                        <p class="text-sm text-gray-600 dark:text-gray-300">{{ $instruction }}</p>
                    </div>

                    <div class="flex shrink-0 flex-wrap items-center gap-2">
                        <x-filament::button tag="a" :href="'#appointment-guide-'.$target" size="sm" color="gray" outlined>
                            {{ $jumpLabel }}
                        </x-filament::button>
                        <x-filament::button type="button" size="sm" color="gray" link wire:click="closeAppointmentGuide">
                            Encerrar guia
                        </x-filament::button>
                    </div>
                </div>
            </aside>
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
