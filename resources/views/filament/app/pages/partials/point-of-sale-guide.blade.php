@php
    [$number, $heading, $instruction, $target, $jumpLabel] = match ($step) {
        'items' => [1, 'Adicione um item', 'Busque um produto ou serviço e clique em Adicionar.', 'pos-search', 'Ver catálogo'],
        'review' => [2, 'Confira o carrinho', 'Revise os itens e as quantidades. O cliente é opcional. Depois, clique em Ir para pagamento.', 'pos-cart', 'Ver carrinho'],
        'payment' => [3, 'Informe o pagamento', 'Preencha Valor, Forma e Conta. Use a conta em que recebeu o pagamento.', 'pos-payment-heading', 'Ver campos'],
        'confirm' => [4, 'Finalize a venda', 'Confira o total e, depois de receber, clique em Finalizar venda.', 'pos-finalize-sale', 'Ver botão'],
        'complete' => [null, 'Venda registrada', "A venda #{$guidedSaleId} foi finalizada.", null, null],
    };
@endphp

<aside
    class="sticky top-16 z-10 rounded-2xl border border-primary-200 bg-white px-4 py-3 shadow-sm lg:col-span-2 dark:border-primary-800 dark:bg-gray-900"
    aria-label="Guia de venda no PDV"
>
    <div class="flex flex-wrap items-center justify-between gap-2.5">
        <div class="min-w-0 space-y-0.5" role="status" aria-atomic="true">
            <p class="text-xs font-medium text-primary-700 dark:text-primary-400">
                {{ $number === null ? 'Guia concluído' : "Me guie na tela · Passo {$number} de 4" }}
            </p>
            <h2 class="text-base font-semibold">{{ $heading }}</h2>
            <p class="text-sm text-gray-600 dark:text-gray-300">{{ $instruction }}</p>
        </div>

        <div class="flex shrink-0 flex-wrap items-center gap-2">
            @if ($target !== null)
                <x-filament::button tag="a" :href="'#'.$target" size="sm" color="gray" outlined>
                    {{ $jumpLabel }}
                </x-filament::button>
            @endif
            <x-filament::button type="button" size="sm" color="gray" link wire:click="closeSaleGuide">
                {{ $number === null ? 'Concluir guia' : 'Encerrar guia' }}
            </x-filament::button>
        </div>
    </div>
</aside>
