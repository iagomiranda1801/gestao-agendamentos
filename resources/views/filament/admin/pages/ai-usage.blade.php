<x-filament-panels::page>
    <x-filament::section heading="Transcrições de áudio" description="Cada empresa usa o próprio fuso horário. A franquia mensal soma WhatsApp e Assistente IA.">
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
            <label class="space-y-1 text-sm">Mês
                <x-filament::input.wrapper>
                    <x-filament::input type="month" wire:model.live="month" required />
                </x-filament::input.wrapper>
            </label>
            @foreach ([
                ['company', 'Empresa', $companies->pluck('name', 'id')],
                ['channel', 'Canal', $channels],
                ['model', 'Modelo', $models],
                ['keySource', 'Chave', ['company' => 'Empresa', 'platform' => 'Plataforma']],
            ] as [$field, $label, $options])
                <label class="space-y-1 text-sm">{{ $label }}
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.live="{{ $field }}">
                            <option value="">Todos</option>
                            @foreach ($options as $value => $text)
                                <option value="{{ $value }}">{{ $text }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
            @endforeach
        </div>
        <div class="mt-3 flex justify-end">
            <x-filament::button wire:click="resetFilters" size="sm" color="gray">Limpar filtros</x-filament::button>
        </div>
    </x-filament::section>

    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4" aria-live="polite">
        @foreach ([
            'Áudios transcritos' => $rows->sum('completed'),
            'Minutos utilizados' => number_format($rows->sum('duration') / 60, 2, ',', '.'),
            'Falhas ou inaudíveis' => $rows->sum('failures'),
            'Custo informado' => $rows->count() && $rows->pluck('cost')->filter(fn ($cost) => $cost !== null)->isEmpty() ? '—' : 'US$ '.number_format($rows->sum('cost'), 6, ',', '.'),
        ] as $label => $value)
            <x-filament::section>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ $label }}</p>
                <p class="mt-1 break-words text-lg font-semibold tabular-nums">{{ $value }}</p>
            </x-filament::section>
        @endforeach
    </div>

    <x-filament::section heading="Uso por empresa">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm tabular-nums">
                <thead class="text-gray-500 dark:text-gray-400">
                    <tr>
                        @foreach (['Empresa', 'Áudios', 'Minutos', 'Falhas', 'Custo em US$', 'Uso mensal / franquia atual'] as $label)
                            <th class="px-3 py-2 font-medium">{{ $label }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                    @forelse ($results as $result)
                        @php($row = $result['row'])
                        <tr>
                            <td class="px-3 py-4"><a class="font-semibold text-primary-600 hover:underline dark:text-primary-400" href="{{ $result['url'] }}">{{ $result['name'] }}</a></td>
                            <td class="px-3">{{ $row?->completed ?? 0 }}</td>
                            <td class="px-3">{{ number_format(($row?->duration ?? 0) / 60, 2, ',', '.') }}</td>
                            <td class="px-3">{{ $row?->failures ?? 0 }}</td>
                            <td class="px-3">{{ $row?->cost === null ? '—' : number_format($row->cost, 6, ',', '.') }}{{ $row?->missing_cost ? '*' : '' }}</td>
                            <td class="min-w-40 px-3">
                                <x-filament::badge :color="$result['percent'] >= 100 ? 'danger' : ($result['percent'] >= 80 ? 'warning' : 'gray')">
                                    {{ $result['percent'] }}% de {{ $result['minutes'] }} min
                                </x-filament::badge>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-8 text-center">Nenhuma empresa com áudio ou consumo no período.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">Só transcrições concluídas consomem minutos. O custo soma os valores informados pelo OpenRouter, inclusive para áudios inaudíveis. Os filtros não alteram o percentual mensal.</p>
        @if ($rows->sum('missing_cost'))
            <p class="mt-2 text-sm">* {{ $rows->sum('missing_cost') }} solicitações sem custo informado. O total pode ser parcial.</p>
        @endif
        @if ($rows->sum('pending_count'))
            <p class="mt-2 text-sm">Aguardando processamento de {{ $rows->sum('pending_count') }} solicitações.</p>
        @endif
    </x-filament::section>
</x-filament-panels::page>
