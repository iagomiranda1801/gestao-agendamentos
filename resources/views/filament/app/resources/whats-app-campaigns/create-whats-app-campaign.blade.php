@php
    use Filament\Support\Icons\Heroicon;

    $guideStep = $this->campaignGuideStep;
@endphp

<x-filament-panels::page>
    <div
        x-data
        x-on:campaign-guide-closed.window="
            const url = new URL(window.location.href);
            if (url.searchParams.get('guia') === 'campanha-whatsapp') {
                url.searchParams.delete('guia');
                window.history.replaceState(window.history.state, '', url);
            }
        "
        @if ($guideStep !== null)
            data-campaign-guide-step="{{ $guideStep }}"
        @endif
        class="space-y-4"
    >
        @if ($guideStep !== null)
            @php
                $submitLabel = $this->campaignSubmitLabel();
                [$number, $heading, $instruction, $jumpLabel, $advanceLabel] = match ($guideStep) {
                    'audience' => [1, 'Escolha quem vai receber', 'Em “Para quem?”, escolha o público e confira o total em Destinatários. A campanha usa apenas clientes que autorizaram o recebimento.', 'Ver público', 'Público conferido'],
                    'message' => [2, 'Escreva a mensagem', 'Escolha um modelo ou escreva sua mensagem. Use {nome} para personalizar e confira a Prévia. Você também pode incluir uma imagem.', 'Ver mensagem', 'Mensagem pronta'],
                    'delivery' => [3, 'Defina quando enviar', 'Escolha “Enviar agora” para colocar na fila ao confirmar ou “Agendar envio” e informe a data e a hora.', 'Ver opções de envio', 'Revisar campanha'],
                    'review' => [4, 'Revise e confirme', "Confira o público, a prévia e o horário. Quando estiver tudo certo, clique em “{$submitLabel}”.", 'Ver botão de envio', null],
                };
            @endphp

            @include('filament.app.resources.partials.form-guide', [
                'guideLabel' => 'Guia de campanha WhatsApp',
                'targetId' => 'campaign-guide-'.$guideStep,
                'advanceLabel' => $this->canAdvanceCampaignGuide ? $advanceLabel : null,
                'advanceAction' => 'advanceCampaignGuide',
                'closeAction' => 'closeCampaignGuide',
            ])
        @elseif ($this::canGuideCampaign())
            <div class="flex justify-end">
                <x-filament::button
                    type="button"
                    size="sm"
                    color="gray"
                    outlined
                    :icon="Heroicon::OutlinedAcademicCap"
                    wire:click="startCampaignGuide"
                >Me guie na tela</x-filament::button>
            </div>
        @endif

        {{ $this->content }}
    </div>
</x-filament-panels::page>
