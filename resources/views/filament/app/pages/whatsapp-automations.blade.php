@php
    use App\Enums\WhatsAppAutomationType;
    use Filament\Support\Icons\Heroicon;

    $number = $this->automationGuideStep;
    if ($number !== null) {
        $birthday = $this->automationGuideType === WhatsAppAutomationType::Birthday;
        [$heading, $instruction, $target, $jumpLabel, $advanceLabel] = match ($number) {
            1 => ['Escolha a automação', 'Você pode editar a regra e decidir se ela deve ficar ativa antes de salvar.', null, null, null],
            2 => $birthday
                ? ['Defina quando enviar', 'Escolha o horário de início no fuso da empresa. Ative a regra se quiser enviar no dia do aniversário aos clientes que autorizaram.', 'birthday-settings', 'Ver horário e ativação', 'Continuar']
                : ['Defina as condições de reconquista', 'Informe os dias sem visita, o intervalo entre mensagens e a faixa de horários. Ative a regra se quiser alcançar clientes autorizados que ainda estão sem horário futuro.', 'win-back-settings', 'Ver condições e ativação', 'Continuar'],
            3 => $birthday
                ? ['Personalize a mensagem', 'Edite o texto de aniversário. Use {nome} e {empresa} para personalizar. Se oferecer um desconto, preencha o campo de cupom.', 'birthday-message', 'Ver mensagem', 'Revisar']
                : ['Personalize a mensagem', 'Escreva o convite para o cliente voltar. Use {nome} para personalizar e {link} para incluir o endereço de agendamento.', 'win-back-message', 'Ver mensagem', 'Revisar'],
            4 => ['Revise e salve', 'Confira os horários, a mensagem e se a regra deve ficar ativa. Clique em Salvar para aplicar as alterações da tela.', 'review', 'Ver botão Salvar', null],
        };
        $guideChoices = $number === 1 ? [
            'Aniversário' => "chooseAutomationGuideType('birthday')",
            ...($this->canConfigureWinBack() ? ['Quem sumiu' => "chooseAutomationGuideType('win_back')"] : []),
        ] : [];
    }
@endphp

<x-filament-panels::page>
    <div
        x-data
        x-on:automation-guide-closed.window="
            const url = new URL(window.location.href);
            if (url.searchParams.get('guia') === 'automacoes-whatsapp') {
                url.searchParams.delete('guia');
                window.history.replaceState(window.history.state, '', url);
            }
        "
        @if ($number !== null && $target !== null)
            data-automation-guide-step="{{ $target }}"
        @endif
        class="space-y-4"
    >
        @if ($number !== null)
            @include('filament.app.resources.partials.form-guide', [
                'guideLabel' => 'Guia de automações WhatsApp',
                'targetId' => $target === null ? null : 'automation-guide-'.$target,
                'advanceAction' => 'advanceAutomationGuide',
                'closeAction' => 'closeAutomationGuide',
            ])
        @elseif ($this::canGuideAutomations())
            <div class="flex justify-end">
                <x-filament::button
                    type="button"
                    size="sm"
                    color="gray"
                    outlined
                    :icon="Heroicon::OutlinedAcademicCap"
                    wire:click="startAutomationGuide"
                >Me guie na tela</x-filament::button>
            </div>
        @endif

        {{ $this->content }}
    </div>
</x-filament-panels::page>
