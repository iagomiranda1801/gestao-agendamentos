<aside
    aria-label="{{ $guideLabel }}"
    class="z-10 rounded-2xl border border-primary-200 bg-white px-4 py-3 shadow-sm lg:sticky lg:top-16 dark:border-primary-800 dark:bg-gray-900"
>
    <div class="flex flex-wrap items-center justify-between gap-2.5">
        <div class="min-w-0 space-y-0.5" role="status" aria-atomic="true">
            <p class="text-xs font-medium text-primary-700 dark:text-primary-400">Me guie na tela · Passo {{ $number }} de {{ $totalSteps ?? 4 }}</p>
            <h2 class="text-base font-semibold">{{ $heading }}</h2>
            <p class="text-sm text-gray-600 dark:text-gray-300">{{ $instruction }}</p>
        </div>

        <div class="flex shrink-0 flex-wrap items-center gap-2">
            @isset($targetId)
                <x-filament::button tag="a" :href="'#'.$targetId" size="sm" color="gray" outlined>
                    {{ $jumpLabel }}
                </x-filament::button>
            @endisset
            @foreach ($guideChoices ?? [] as $label => $action)
                <x-filament::button type="button" size="sm" color="gray" outlined wire:click="{{ $action }}" wire:loading.attr="disabled">
                    {{ $label }}
                </x-filament::button>
            @endforeach
            @isset($advanceLabel)
                <x-filament::button type="button" size="sm" wire:click="{{ $advanceAction }}" wire:loading.attr="disabled">
                    {{ $advanceLabel }}
                </x-filament::button>
            @endisset
            <x-filament::button type="button" size="sm" color="gray" link wire:click="{{ $closeAction }}">
                Encerrar guia
            </x-filament::button>
        </div>
    </div>
</aside>
