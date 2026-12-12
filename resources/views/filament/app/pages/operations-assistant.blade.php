@php
    use App\Filament\App\Pages\PointOfSalePage;
    use App\Filament\App\Pages\UsageGuidesPage;
    use App\Filament\App\Pages\WhatsAppAutomationsPage;
    use App\Filament\App\Resources\Appointments\Pages\CreateAppointment;
    use App\Filament\App\Resources\Clients\Pages\CreateClient;
    use App\Filament\App\Resources\WhatsAppCampaigns\Pages\CreateWhatsAppCampaign;
    use App\Support\CompanyTerminology;
    use Filament\Support\Icons\Heroicon;

    $actions = $this::allowedActions();
    $voice = app(\App\Services\AI\CompanyAudioService::class)->enabled(filament()->getTenant(), \App\Models\AudioUsage::ASSISTANT);
    $selected = collect($actions)->first(fn ($action) => $action->value === $selectedAction);
    $canGuideSale = PointOfSalePage::canGuideSale();
    $canGuideAppointment = CreateAppointment::canGuideAppointment();
    $canGuideCampaign = CreateWhatsAppCampaign::canGuideCampaign();
    $canGuideAutomations = WhatsAppAutomationsPage::canGuideAutomations();
    $canGuideClient = CreateClient::canGuideClient();
    $clientLabel = CompanyTerminology::client(capitalized: false);
    $placeholder = $selected?->example() ?? match (true) {
        $canGuideAppointment => 'Me ensina a fazer um agendamento.',
        $canGuideSale => 'Me ensina a fazer uma venda no PDV.',
        $canGuideCampaign => 'Me ensina a criar uma campanha de WhatsApp.',
        $canGuideAutomations => 'Me ensina a configurar as automações do WhatsApp.',
        $canGuideClient => "Me ensina a cadastrar um {$clientLabel}.",
        default => ($actions[0] ?? null)?->example(),
    };
@endphp

<x-filament-panels::page>
    @if (UsageGuidesPage::canAccess())
        <x-filament::section heading="Me guie na tela">
            <div class="space-y-4">
                <x-filament::button tag="a" :href="UsageGuidesPage::getUrl()" color="gray" :icon="Heroicon::OutlinedAcademicCap">
                    Ver todos os Guias de Uso
                </x-filament::button>
                @if ($canGuideAppointment)
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <p class="text-sm text-gray-600 dark:text-gray-300">Acompanhe o preenchimento de um agendamento na Agenda.</p>
                        <x-filament::button
                            tag="a"
                            :href="CreateAppointment::appointmentGuideUrl()"
                            :icon="\Filament\Support\Icons\Heroicon::OutlinedAcademicCap"
                        >Aprender a agendar</x-filament::button>
                    </div>
                @endif
                @if ($canGuideSale)
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <p class="text-sm text-gray-600 dark:text-gray-300">Acompanhe cada etapa enquanto faz a venda no PDV.</p>
                        <x-filament::button
                            tag="a"
                            :href="PointOfSalePage::saleGuideUrl()"
                            :icon="\Filament\Support\Icons\Heroicon::OutlinedAcademicCap"
                        >Aprender a vender no PDV</x-filament::button>
                    </div>
                @endif
                @if ($canGuideCampaign)
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <p class="text-sm text-gray-600 dark:text-gray-300">Escolha o público, escreva a mensagem e configure o envio pelo WhatsApp.</p>
                        <x-filament::button
                            tag="a"
                            :href="CreateWhatsAppCampaign::campaignGuideUrl()"
                            :icon="\Filament\Support\Icons\Heroicon::OutlinedAcademicCap"
                        >Aprender a criar campanha</x-filament::button>
                    </div>
                @endif
                @if ($canGuideAutomations)
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <p class="text-sm text-gray-600 dark:text-gray-300">Configure as mensagens de aniversário e de reconquista de clientes.</p>
                        <x-filament::button
                            tag="a"
                            :href="WhatsAppAutomationsPage::automationGuideUrl()"
                            :icon="\Filament\Support\Icons\Heroicon::OutlinedAcademicCap"
                        >Aprender a configurar automações</x-filament::button>
                    </div>
                @endif
                @if ($canGuideClient)
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <p class="text-sm text-gray-600 dark:text-gray-300">Preencha os dados de contato e confira os aceites de WhatsApp.</p>
                        <x-filament::button
                            tag="a"
                            :href="CreateClient::clientGuideUrl()"
                            :icon="\Filament\Support\Icons\Heroicon::OutlinedAcademicCap"
                        >Aprender a cadastrar {{ $clientLabel }}</x-filament::button>
                    </div>
                @endif
            </div>
        </x-filament::section>
    @endif

    @if ($actions !== [] || $voice)
    <x-filament::section
        heading="O que você quer fazer?"
        :description="$voice ? 'Fale ou digite o pedido. Confira a transcrição e revise o formulário antes de salvar.' : 'Escreva seu pedido e confira o formulário preenchido antes de salvar.'"
    >
        @if ($this->configured || $voice)
            <form wire:submit="prepare" class="space-y-5" x-data="{ busy: false }" x-on:audio-busy="busy = $event.detail">
                @if ($this->configured && $actions !== [])
                <div class="flex flex-wrap gap-2" role="group" aria-label="Escolher operação">
                    <x-filament::button
                        type="button"
                        :color="$selected === null ? 'primary' : 'gray'"
                        :outlined="$selected !== null"
                        :aria-pressed="$selected === null ? 'true' : 'false'"
                        wire:click="chooseAction"
                        wire:loading.attr="disabled"
                    >
                        Texto livre
                    </x-filament::button>
                    @foreach ($actions as $action)
                        <x-filament::button
                            type="button"
                            :color="$action === $selected ? 'primary' : 'gray'"
                            :outlined="$action !== $selected"
                            :aria-pressed="$action === $selected ? 'true' : 'false'"
                            wire:click="chooseAction('{{ $action->value }}')"
                            wire:loading.attr="disabled"
                        >
                            {{ $action->label() }}
                        </x-filament::button>
                    @endforeach
                </div>

                @endif
                @if ($voice)
                    @include('filament.app.pages.partials.assistant-recorder')
                @endif
                <div class="space-y-2">
                    <label for="operations-assistant-request" class="text-sm font-medium">Seu pedido</label>
                    <textarea
                        id="operations-assistant-request"
                        wire:model="requestText"
                        wire:loading.attr="disabled"
                        wire:target="prepare"
                        rows="4"
                        maxlength="2500"
                        required
                        placeholder="{{ $placeholder }}"
                        @error('requestText') aria-invalid="true" aria-describedby="operations-assistant-error" @enderror
                        class="block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-950 outline-offset-2 focus:border-primary-500 dark:border-gray-700 dark:bg-gray-900 dark:text-white"
                    ></textarea>
                    @error('requestText')
                        <p id="operations-assistant-error" class="text-sm text-danger-600 dark:text-danger-400" role="alert">{{ $message }}</p>
                    @enderror
                </div>

                <div class="flex flex-wrap items-center gap-3">
                    <x-filament::button type="submit" x-bind:disabled="busy" wire:loading.attr="disabled">
                        {{ $actions === [] ? 'Abrir guia' : 'Preparar formulário' }}
                    </x-filament::button>
                    <span wire:loading wire:target="prepare" class="text-sm text-gray-500 dark:text-gray-400" role="status">
                        Preparando seu formulário…
                    </span>
                </div>
            </form>
        @endif
        @if (! $this->configured && $actions !== [])
            <div class="space-y-3">
                <p class="text-sm text-gray-600 dark:text-gray-300">Configure o provedor, o modelo e a chave de IA da empresa para começar.</p>
                @if (\App\Filament\App\Pages\SchedulingSettingsPage::canAccess())
                    <x-filament::button
                        tag="a"
                        :href="\App\Filament\App\Pages\SchedulingSettingsPage::getUrl()"
                        color="gray"
                    >
                        Abrir configurações da agenda
                    </x-filament::button>
                @else
                    <p class="text-sm text-gray-600 dark:text-gray-300">Peça a configuração a um administrador da empresa.</p>
                @endif
            </div>
        @endif
    </x-filament::section>
    @endif
</x-filament-panels::page>
