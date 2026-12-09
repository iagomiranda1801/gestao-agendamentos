@php
    use App\Filament\App\Support\PointOfSaleCart;
    use App\Models\Product;
    use Filament\Support\Icons\Heroicon;

    $cart = $this->cart;
    $rows = $cart['rows'];
    $money = PointOfSaleCart::formatMoney(...);
    $quantity = PointOfSaleCart::formatQuantity(...);
    $products = $catalogTab === 'products';
    $canDiscount = \App\Support\CurrentCompanyAccess::allows(\App\Enums\CompanyPermission::ApplySaleDiscount);
    $cartInput = 'block w-full rounded-lg border border-gray-300 bg-white px-2.5 py-1.5 text-sm text-gray-950 shadow-sm focus:border-primary-500 focus:ring-1 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-900 dark:text-white';
    $guideStep = $this->saleGuideStep;
@endphp

<x-filament-panels::page>
    <div
        x-data
        x-on:pos-focus-search.window="$nextTick(() => document.getElementById('pos-search')?.focus())"
        x-on:pos-focus-payment.window="$nextTick(() => document.getElementById('pos-payment-heading')?.focus())"
        x-on:pos-guide-closed.window="
            const url = new URL(window.location.href);
            if (url.searchParams.has('guia')) {
                url.searchParams.delete('guia');
                window.history.replaceState(window.history.state, '', url);
            }
        "
        data-pos-guide-step="{{ $guideStep }}"
        @class([
            'grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(21rem,38%)] 2xl:gap-7',
            'pb-20 lg:pb-0' => ! $paymentOpen && $rows !== [],
        ])
    >
        @if ($guideStep !== null)
            @include('filament.app.pages.partials.point-of-sale-guide', ['step' => $guideStep])
        @elseif ($this::canGuideSale())
            <div class="flex justify-end lg:col-span-2">
                <x-filament::button
                    type="button"
                    size="sm"
                    color="gray"
                    outlined
                    :icon="Heroicon::OutlinedAcademicCap"
                    wire:click="startSaleGuide"
                >Me guie na tela</x-filament::button>
            </div>
        @endif

        <section id="pos-workspace" class="min-w-0" aria-label="{{ $paymentOpen ? 'Pagamento' : 'Catálogo' }}">
            @if ($paymentOpen)
                <section class="space-y-5 rounded-2xl bg-white p-4 ring-1 ring-gray-950/5 sm:p-6 dark:bg-gray-900 dark:ring-white/10">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <h2 id="pos-payment-heading" tabindex="-1" class="text-xl font-semibold">Pagamento</h2>
                        <x-filament::button type="button" color="gray" outlined :icon="Heroicon::OutlinedArrowLeft" wire:click="returnToCatalog">
                            Voltar ao catálogo
                        </x-filament::button>
                    </div>

                    <form id="point-of-sale-form" wire:submit="save" class="space-y-5">
                        <div wire:key="pos-payment-fields-{{ $saleGuideActive ? 'guided' : 'standard' }}">
                            {{ $this->paymentForm }}
                        </div>

                        @error('payments')
                            <p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                        @enderror

                        <x-filament::button
                            id="pos-finalize-sale"
                            type="submit"
                            data-pos-guide-target="confirm"
                            :icon="Heroicon::OutlinedCheckCircle"
                            :disabled="$rows === []"
                            wire:loading.attr="disabled"
                            wire:target="save"
                        >
                            Finalizar venda
                        </x-filament::button>
                    </form>
                </section>
            @else
                @php
                    $catalog = $this->catalog;
                @endphp

                <section id="pos-catalog" class="space-y-4 scroll-mt-20">
                    <div class="space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div class="inline-flex rounded-xl bg-gray-100 p-1 dark:bg-gray-800" role="group" aria-label="Tipo de item">
                                <button
                                    type="button"
                                    wire:click="selectCatalog('products')"
                                    aria-pressed="{{ $products ? 'true' : 'false' }}"
                                    @class([
                                        'rounded-lg px-3.5 py-2 text-sm font-medium transition',
                                        'bg-white text-gray-950 shadow-sm dark:bg-gray-700 dark:text-white' => $products,
                                        'text-gray-600 hover:text-gray-950 dark:text-gray-300 dark:hover:text-white' => ! $products,
                                    ])
                                >Produtos</button>
                                <button
                                    type="button"
                                    wire:click="selectCatalog('services')"
                                    aria-pressed="{{ $products ? 'false' : 'true' }}"
                                    @class([
                                        'rounded-lg px-3.5 py-2 text-sm font-medium transition',
                                        'bg-white text-gray-950 shadow-sm dark:bg-gray-700 dark:text-white' => ! $products,
                                        'text-gray-600 hover:text-gray-950 dark:text-gray-300 dark:hover:text-white' => $products,
                                    ])
                                >Serviços</button>
                            </div>

                            {{ $products ? $this->createCatalogProductAction : $this->createCatalogServiceAction }}
                        </div>

                        <label for="pos-search" class="sr-only">{{ $products ? 'Buscar produtos' : 'Buscar serviços' }}</label>
                        <x-filament::input.wrapper :prefix-icon="Heroicon::OutlinedMagnifyingGlass">
                            <x-filament::input
                                type="search"
                                id="pos-search"
                                data-pos-guide-target="items"
                                wire:model.live.debounce.250ms="search"
                                wire:keydown.enter.prevent="scanProduct($event.target.value)"
                                :placeholder="$products ? 'Buscar por nome, SKU ou código de barras' : 'Buscar serviço por nome'"
                                maxlength="120"
                                autocomplete="off"
                            />
                        </x-filament::input.wrapper>
                        @error('search')
                            <p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="grid grid-cols-2 gap-3 xl:grid-cols-3 min-[1720px]:grid-cols-4" aria-label="{{ $products ? 'Produtos no catálogo' : 'Serviços no catálogo' }}">
                        @forelse ($catalog as $item)
                            @php
                                $isProduct = $item instanceof Product;
                                $tracksStock = $isProduct && $item->tracks_stock;
                                $stock = $tracksStock ? $item->getCurrentStockQuantity() : null;
                                $unavailable = $stock !== null && bccomp($stock, '0', 4) <= 0;
                                $image = $item->imageUrl();
                                $add = ($isProduct ? 'addProduct' : 'addService')."({$item->getKey()})";
                            @endphp
                            <article
                                wire:key="pos-{{ $catalogTab }}-{{ $item->getKey() }}"
                                class="group flex min-w-0 flex-col overflow-hidden rounded-2xl bg-white ring-1 ring-gray-950/5 transition hover:ring-primary-500/40 dark:bg-gray-900 dark:ring-white/10"
                            >
                                <div class="relative grid aspect-video place-items-center overflow-hidden bg-primary-50/70 dark:bg-primary-950/35">
                                    <x-filament::icon
                                        :icon="$isProduct ? Heroicon::OutlinedCube : Heroicon::OutlinedScissors"
                                        class="size-8 text-primary-500/60 dark:text-primary-400/70"
                                        aria-hidden="true"
                                    />
                                    @if ($image)
                                        <img src="{{ $image }}" alt="" loading="lazy" decoding="async" x-on:error="$el.remove()" class="absolute inset-0 size-full bg-white object-cover dark:bg-gray-900">
                                    @endif
                                </div>
                                <div class="flex flex-1 flex-col gap-2 p-3">
                                    <h3 class="line-clamp-2 min-h-10 break-words text-sm font-semibold leading-5 text-gray-950 dark:text-white">
                                        {{ $item->name }}
                                    </h3>
                                    <div class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
                                        <span class="text-base font-semibold tabular-nums">{{ $money((string) ($isProduct ? $item->sale_price : $item->price)) }}</span>
                                        @if ($tracksStock)
                                            <span @class(['text-xs', 'text-danger-600 dark:text-danger-400' => $unavailable, 'text-gray-600 dark:text-gray-300' => ! $unavailable])>
                                                {{ $unavailable ? 'Sem estoque' : $quantity($stock).' '.($item->measurementUnit?->symbol ?? 'un').' em estoque' }}
                                            </span>
                                        @elseif (! $isProduct)
                                            <span class="text-xs text-gray-600 dark:text-gray-300">{{ $item->duration_minutes }} min</span>
                                        @endif
                                    </div>
                                    <div class="mt-auto pt-1">
                                        <x-filament::button
                                            type="button"
                                            size="sm"
                                            :color="$unavailable ? 'gray' : 'primary'"
                                            outlined
                                            :disabled="$unavailable"
                                            :icon="Heroicon::OutlinedPlus"
                                            :aria-label="$unavailable ? $item->name.' sem estoque' : 'Adicionar '.$item->name"
                                            wire:click="{{ $add }}"
                                            wire:loading.attr="disabled"
                                            wire:target="{{ $add }}"
                                            class="w-full"
                                        >Adicionar</x-filament::button>
                                    </div>
                                </div>
                            </article>
                        @empty
                            <div class="col-span-full rounded-2xl border border-dashed border-gray-300 p-8 text-center dark:border-gray-700">
                                <p class="font-medium">{{ filled($search) ? 'Nenhum resultado para essa busca' : ($products ? 'Nenhum produto disponível para venda' : 'Nenhum serviço disponível para venda') }}</p>
                                @if (filled($search))
                                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">Confira a busca ou tente outro termo.</p>
                                @endif
                            </div>
                        @endforelse
                    </div>

                    @if ($catalog->hasPages())
                        <nav aria-label="Paginação do catálogo" class="flex justify-center py-1">
                            <div class="inline-flex items-center gap-1 rounded-xl bg-white p-1 shadow-sm ring-1 ring-gray-950/10 dark:bg-gray-900 dark:ring-white/10">
                                <x-filament::icon-button
                                    :icon="Heroicon::OutlinedChevronLeft"
                                    color="gray"
                                    label="Página anterior"
                                    :disabled="$catalog->onFirstPage()"
                                    wire:click="previousPage('catalogPage')"
                                    x-on:click="document.getElementById('pos-catalog')?.scrollIntoView({ block: 'start' })"
                                />
                                <span aria-live="polite" class="min-w-20 px-2 text-center text-sm font-medium tabular-nums text-gray-700 dark:text-gray-200">
                                    Página {{ $catalog->currentPage() }}
                                </span>
                                <x-filament::icon-button
                                    :icon="Heroicon::OutlinedChevronRight"
                                    color="gray"
                                    label="Próxima página"
                                    :disabled="! $catalog->hasMorePages()"
                                    wire:click="nextPage('catalogPage')"
                                    x-on:click="document.getElementById('pos-catalog')?.scrollIntoView({ block: 'start' })"
                                />
                            </div>
                        </nav>
                    @endif
                </section>
            @endif
        </section>

        <aside
            id="pos-cart"
            @class([
                'min-w-0 scroll-mt-20 lg:sticky',
                'lg:top-20' => $guideStep === null,
                'lg:top-48' => $guideStep !== null,
            ])
            aria-labelledby="pos-cart-heading"
        >
            <section class="divide-y divide-gray-100 overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:divide-gray-800 dark:bg-gray-900 dark:ring-white/10">
                <div class="flex flex-wrap items-center justify-between gap-3 px-4 py-4 sm:px-5">
                    <div class="flex items-center gap-2.5">
                        <x-filament::icon :icon="Heroicon::OutlinedShoppingCart" class="size-5 text-primary-600 dark:text-primary-400" aria-hidden="true" />
                        <h2 id="pos-cart-heading" class="text-lg font-semibold">Carrinho</h2>
                        @if ($rows !== [])
                            <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium tabular-nums text-gray-700 dark:bg-gray-800 dark:text-gray-200">{{ count($rows) }}</span>
                        @endif
                    </div>
                    {{ $this->addCustomItemAction }}
                </div>

                @foreach (['cart', 'items', 'final_amount', 'discount_amount', 'reference_key'] as $field)
                    @error($field)
                        <p role="alert" class="px-4 py-2 text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                    @enderror
                @endforeach

                @if ($rows === [])
                    <div class="px-4 py-8 text-center sm:px-5">
                        <p class="font-medium">Seu carrinho está vazio</p>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">Escolha um produto ou serviço para iniciar a venda.</p>
                    </div>
                @else
                    <ul class="divide-y divide-gray-100 lg:max-h-[37vh] lg:overflow-y-auto dark:divide-gray-800">
                        @foreach ($rows as $key => $line)
                            <li wire:key="pos-cart-{{ $key }}" class="space-y-2.5 px-4 py-3.5 sm:px-5">
                                <div class="flex items-start gap-2.5">
                                    <div class="grid size-10 shrink-0 place-items-center overflow-hidden rounded-lg bg-primary-50 dark:bg-primary-950/35">
                                        @if ($line['image'])
                                            <img src="{{ $line['image'] }}" alt="" loading="lazy" class="size-full object-cover">
                                        @else
                                            <x-filament::icon :icon="Heroicon::OutlinedShoppingBag" class="size-4 text-primary-600 dark:text-primary-400" aria-hidden="true" />
                                        @endif
                                    </div>
                                    <div class="min-w-0 flex-1">
                                        <p class="break-words text-sm font-semibold">{{ $line['name'] }}</p>
                                        <p class="text-xs tabular-nums text-gray-600 dark:text-gray-300">{{ $money($line['price']) }} / {{ $line['unit'] }}</p>
                                    </div>
                                    <button
                                        type="button"
                                        aria-label="Remover {{ $line['name'] }}"
                                        wire:click="removeItem(@js((string) $key))"
                                        class="grid size-8 shrink-0 place-items-center rounded-lg text-gray-500 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-400 dark:hover:bg-gray-800 dark:hover:text-white"
                                    >
                                        <x-filament::icon :icon="Heroicon::OutlinedTrash" class="size-4" aria-hidden="true" />
                                    </button>
                                </div>
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <div class="inline-flex items-center gap-1 rounded-lg bg-gray-100 p-1 dark:bg-gray-800">
                                        <button type="button" aria-label="Diminuir quantidade de {{ $line['name'] }}" wire:click="changeQuantity(@js((string) $key), -1)" @disabled(! $line['can_decrement']) class="grid size-8 place-items-center rounded-md text-lg leading-none hover:bg-white disabled:opacity-40 dark:hover:bg-gray-700">−</button>
                                        <input
                                            type="text"
                                            inputmode="decimal"
                                            aria-label="Quantidade de {{ $line['name'] }}"
                                            wire:model.live.debounce.350ms="data.items.{{ $key }}.quantity"
                                            x-on:keydown.enter.prevent
                                            class="h-8 w-16 rounded-md border-0 bg-white px-1 text-center text-sm tabular-nums dark:bg-gray-900"
                                        >
                                        <button type="button" aria-label="Aumentar quantidade de {{ $line['name'] }}" wire:click="changeQuantity(@js((string) $key), 1)" class="grid size-8 place-items-center rounded-md text-lg leading-none hover:bg-white dark:hover:bg-gray-700">+</button>
                                    </div>
                                    <span class="text-sm font-semibold tabular-nums" aria-label="Subtotal de {{ $line['name'] }}">{{ $money($line['total']) }}</span>
                                </div>
                                @if ($line['alert'])
                                    <p role="alert" class="text-xs font-medium text-danger-600 dark:text-danger-400">{{ $line['alert'] }}</p>
                                @endif
                                @foreach (['item_type', 'product_id', 'service_id', 'name', 'quantity', 'unit_price', 'discount_amount'] as $field)
                                    @error("items.{$key}.{$field}")
                                        <p role="alert" class="text-xs text-danger-600 dark:text-danger-400">{{ $message }}</p>
                                    @enderror
                                @endforeach

                                <details class="text-xs">
                                    <summary class="cursor-pointer font-medium text-gray-600 dark:text-gray-300">Editar item</summary>
                                    <div class="mt-2 grid grid-cols-2 gap-2">
                                        @if ($line['custom'])
                                            <label class="col-span-2 space-y-1">
                                                <span>Descrição</span>
                                                <input type="text" maxlength="255" wire:model.live.debounce.350ms="data.items.{{ $key }}.name" class="{{ $cartInput }}">
                                            </label>
                                        @endif
                                        <label class="space-y-1">
                                            <span>Preço unitário</span>
                                            <input type="text" inputmode="decimal" wire:model.live.debounce.350ms="data.items.{{ $key }}.unit_price" class="{{ $cartInput }}">
                                        </label>
                                        @if ($canDiscount)
                                            <label class="space-y-1">
                                                <span>Desconto do item</span>
                                                <input type="text" inputmode="decimal" wire:model.live.debounce.350ms="data.items.{{ $key }}.discount_amount" class="{{ $cartInput }}">
                                            </label>
                                        @endif
                                    </div>
                                </details>
                            </li>
                        @endforeach
                    </ul>
                @endif

                <div class="space-y-4 px-4 py-4 sm:px-5">
                    {{ $this->form }}

                    <dl class="space-y-1.5 tabular-nums" aria-live="polite" aria-atomic="true">
                        @if (bccomp($cart['discount'], '0', 2) > 0)
                            <div class="flex justify-between gap-2 text-sm text-gray-600 dark:text-gray-300">
                                <dt>Subtotal</dt><dd>{{ $money($cart['subtotal']) }}</dd>
                            </div>
                            <div class="flex justify-between gap-2 text-sm text-gray-600 dark:text-gray-300">
                                <dt>Desconto geral</dt><dd>− {{ $money($cart['discount']) }}</dd>
                            </div>
                        @endif
                        <div class="flex flex-wrap items-baseline justify-between gap-2">
                            <dt class="text-sm font-medium">Total da venda</dt>
                            <dd class="text-2xl font-semibold tracking-tight text-primary-700 dark:text-primary-400">{{ $money($cart['total']) }}</dd>
                        </div>
                    </dl>
                    @unless ($paymentOpen)
                        <x-filament::button
                            type="button"
                            data-pos-guide-target="review"
                            :icon="Heroicon::OutlinedArrowRight"
                            :color="$rows === [] ? 'gray' : 'primary'"
                            :disabled="$rows === []"
                            wire:click="openPayment"
                            wire:loading.attr="disabled"
                            class="w-full"
                        >Ir para pagamento</x-filament::button>
                    @endunless
                </div>
            </section>
        </aside>

        @if (! $paymentOpen && $rows !== [])
            <div class="pointer-events-none fixed inset-x-0 bottom-0 z-20 flex justify-center p-3 lg:hidden">
                <x-filament::button tag="a" href="#pos-cart" :icon="Heroicon::OutlinedShoppingCart" class="pointer-events-auto shadow-lg">
                    Carrinho · {{ count($rows) }} · {{ $money($cart['total']) }}
                </x-filament::button>
            </div>
        @endif
    </div>
</x-filament-panels::page>
