@php
    use Filament\Support\Icons\Heroicon;

    $guide = $this::GUIDE;
    $number = $this->guideStep;
    if ($number !== null) {
        $steps = $this->guideSteps();
        [$targetId, $heading, $instruction] = $steps[$number - 1];
    }
@endphp

<x-filament-panels::page>
    <div
        class="space-y-4"
        x-data
        x-on:form-guide-closed.window="
            const url = new URL(window.location.href);
            url.searchParams.delete('guia');
            window.history.replaceState(window.history.state, '', url);
        "
        @if ($number !== null) data-form-guide="{{ $targetId }}" @endif
    >
        @if ($number !== null)
            @include('filament.app.resources.partials.form-guide', [
                'guideLabel' => $guide->title(),
                'totalSteps' => defined($this::class.'::GUIDE_STEP_COUNT') ? $this::GUIDE_STEP_COUNT : count($steps),
                'jumpLabel' => 'Ver na tela',
                'guideChoices' => $number > 1 ? ['Voltar' => 'previousGuideStep'] : [],
                'advanceLabel' => $number < count($steps) ? 'Próximo' : null,
                'advanceAction' => 'advanceGuide',
                'closeAction' => 'closeGuide',
            ])
        @elseif ($guide->allowed())
            <div class="flex justify-end">
                <x-filament::button type="button" size="sm" color="gray" outlined :icon="Heroicon::OutlinedAcademicCap" wire:click="startGuide">
                    Me guie na tela
                </x-filament::button>
            </div>
        @endif

        {{ $this->content }}
    </div>
</x-filament-panels::page>
