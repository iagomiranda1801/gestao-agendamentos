<x-filament-widgets::widget>
    @if ($count)
        <div role="status" class="flex flex-wrap items-center justify-between gap-4 rounded-xl bg-warning-50 p-4 ring-1 ring-warning-200 dark:bg-warning-500/10 dark:ring-warning-500/30">
            <div>
                <p class="font-semibold text-warning-800 dark:text-warning-300">
                    {{ $count }} {{ $count === 1 ? 'compra sem vínculo financeiro' : 'compras sem vínculo financeiro' }} · {{ $total }}
                </p>
                <p class="text-sm text-gray-700 dark:text-gray-300">
                    Inclui todos os períodos. Confira se as despesas já foram registradas antes de lançar um pagamento.
                </p>
            </div>
            <x-filament::button tag="a" :href="$url" color="warning" icon="heroicon-o-banknotes">
                Regularizar compras
            </x-filament::button>
        </div>
    @endif
</x-filament-widgets::widget>
