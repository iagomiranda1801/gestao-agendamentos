@php
    use App\Filament\App\Support\UsageGuide;
    use Filament\Support\Icons\Heroicon;

    $guides = collect(UsageGuide::available());
    $progress = $this->progress;
    $finished = $guides->filter(fn ($guide) => isset($progress[$guide->value]))->count();
    $groups = $guides->filter(fn ($guide) => $guide->matches($this->search))->groupBy(fn ($guide) => $guide->group());
@endphp

<x-filament-panels::page>
    <x-filament::section>
        <div class="grid items-center gap-5 md:grid-cols-2">
            <div class="space-y-2">
                <h2 class="font-semibold">Guias concluídos · {{ $finished }} de {{ $guides->count() }}</h2>
                <div class="h-2 w-full overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700" role="progressbar"
                    aria-label="Progresso nos guias" aria-valuemin="0" aria-valuemax="{{ $guides->count() }}" aria-valuenow="{{ $finished }}">
                    <div class="h-full rounded-full bg-primary-600" style="width: {{ 100 * $finished / max(1, $guides->count()) }}%"></div>
                </div>
                <p class="text-sm text-gray-600 dark:text-gray-300">Você aprende nas telas reais da empresa. Confira os dados antes de salvar ou confirmar uma operação.</p>
            </div>
            <x-filament::input.wrapper :prefix-icon="Heroicon::OutlinedMagnifyingGlass">
                <x-filament::input type="search" aria-label="Buscar guias" placeholder="Buscar por tarefa" wire:model.live.debounce.250ms="search" />
            </x-filament::input.wrapper>
        </div>
    </x-filament::section>

    @forelse ($groups as $group => $items)
        <x-filament::section :heading="$group" wire:key="group-{{ $group }}">
            <div class="divide-y divide-gray-200 dark:divide-gray-700">
                @foreach ($items as $guide)
                    @php
                        $done = isset($progress[$guide->value]);
                        $started = array_key_exists($guide->value, $progress);
                    @endphp
                    <div wire:key="guide-{{ $guide->value }}" class="flex flex-wrap items-center justify-between gap-3 py-4 first:pt-0 last:pb-0">
                        <div class="space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <h3 class="font-medium">{{ $guide->title() }}</h3>
                                @if ($started)
                                    <x-filament::badge :color="$done ? 'success' : 'gray'">{{ $done ? 'Concluído' : 'Iniciado' }}</x-filament::badge>
                                @endif
                            </div>
                            <p class="text-sm text-gray-600 dark:text-gray-300">{{ $guide->description() }}</p>
                        </div>
                        <x-filament::button tag="a" :href="$guide->url()" :outlined="$done" :icon="$done ? Heroicon::OutlinedArrowPath : Heroicon::OutlinedArrowRight">
                            {{ $done ? 'Repetir guia' : ($started ? 'Recomeçar guia' : 'Iniciar guia') }}
                        </x-filament::button>
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @empty
        <div role="status" class="space-y-2 text-center">
            <p>Nenhum guia encontrado para essa busca.</p>
            <x-filament::button wire:click="$set('search', '')" color="gray">Limpar busca</x-filament::button>
        </div>
    @endforelse
</x-filament-panels::page>
