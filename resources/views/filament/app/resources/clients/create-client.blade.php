@php
    use App\Support\CompanyTerminology;
    use Filament\Support\Icons\Heroicon;

    $guideStep = $this->clientGuideStep;
@endphp

<x-filament-panels::page>
    <div
        x-data
        x-on:client-guide-closed.window="
            const url = new URL(window.location.href);
            if (url.searchParams.get('guia') === 'novo-cliente') {
                url.searchParams.delete('guia');
                window.history.replaceState(window.history.state, '', url);
            }
        "
        @if ($guideStep !== null)
            data-client-guide-step="{{ $guideStep }}"
        @endif
        class="space-y-4"
    >
        @if ($guideStep !== null)
            @php
                $client = CompanyTerminology::client(capitalized: false);
                [$number, $heading, $instruction, $jumpLabel, $advanceLabel] = match ($guideStep) {
                    'contact' => [1, 'Preencha nome e telefone', "Informe o nome do {$client} e o WhatsApp ou telefone com DDD. Esses dois campos são obrigatórios.", 'Ver dados de contato', null],
                    'details' => [2, 'Complete os dados opcionais', 'Preencha o e-mail, o CPF ou a data de nascimento se precisar. A data de nascimento é usada na automação de aniversário.', 'Ver dados opcionais', 'Continuar'],
                    'preferences' => [3, 'Confira os aceites de WhatsApp', "Confirmações de agendamento e campanhas têm aceites separados. Deixe cada opção ativa conforme a autorização do {$client}.", 'Ver aceites', 'Revisar cadastro'],
                    'review' => [4, 'Revise e crie o cadastro', 'Confira o nome, o telefone e os dados informados. Quando estiver tudo certo, clique em Criar.', 'Ver botão Criar', null],
                };
            @endphp

            @include('filament.app.resources.partials.form-guide', [
                'guideLabel' => 'Guia de cadastro de '.$client,
                'targetId' => 'client-guide-'.$guideStep,
                'advanceAction' => 'advanceClientGuide',
                'closeAction' => 'closeClientGuide',
            ])
        @elseif ($this::canGuideClient())
            <div class="flex justify-end">
                <x-filament::button
                    type="button"
                    size="sm"
                    color="gray"
                    outlined
                    :icon="Heroicon::OutlinedAcademicCap"
                    wire:click="startClientGuide"
                >Me guie na tela</x-filament::button>
            </div>
        @endif

        {{ $this->content }}
    </div>
</x-filament-panels::page>
