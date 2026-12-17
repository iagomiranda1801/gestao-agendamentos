<x-filament-panels::page>
    @php
        $result = $this->result;
        $money = fn ($value) => 'R$ ' . number_format((float) $value, 2, ',', '.');
        $tone = fn ($value) => match (bccomp($value, '0', 2)) {
            1 => 'text-success-700 dark:text-success-400',
            -1 => 'text-danger-700 dark:text-danger-400',
            default => 'text-gray-950 dark:text-white',
        };
    @endphp
    <div class="flex flex-wrap items-center justify-between gap-3">
        {{ $this->filtersForm }}
        <span class="text-sm text-gray-600 dark:text-gray-400">{{ $result['period'] ?? '' }}</span>
    </div>

    @if (! $result)
        <x-filament::section>Informe as duas datas. A data final deve ser igual ou posterior à inicial.</x-filament::section>
    @else
        @php
            $overview = $result['overview'];
            $dre = $overview->dre;
            $margin = $result['margin'] === null ? 'Sem receita no período' : 'Margem de ' . number_format((float) $result['margin'], 1, ',', '.') . '%';
        @endphp
        <div class="grid gap-5 lg:grid-cols-2">
            @foreach ([
                ['Sobra de caixa', 'heroicon-o-wallet', $result['cashSurplus'], 'Recebimentos menos pagamentos do período', [
                    ['Recebido de clientes', $result['received']],
                    ['Compras pagas', $result['purchasesPaid']],
                    ['Outras saídas e taxas', $result['otherPayments']],
                ]],
                ['Lucro operacional', 'heroicon-o-chart-bar', $dre->operationalResult, $margin, [
                    ['Vendas líquidas', $dre->salesRevenue],
                    ['Atendimentos líquidos', bcsub($dre->netRevenue, $dre->salesRevenue, 2)],
                    ['Custo dos itens vendidos e materiais', $dre->materialCost],
                    ['Comissões e taxas', bcadd($dre->commissions, $dre->paymentFees, 2)],
                    ['Outras despesas', $dre->operationalExpenses],
                ]],
            ] as [$title, $icon, $total, $detail, $rows])
                <x-filament::section :heading="$title" :icon="$icon">
                    <div class="space-y-1">
                        <p class="text-3xl font-semibold tracking-tight tabular-nums {{ $tone($total) }}">{{ $money($total) }}</p>
                        <p class="text-sm text-gray-600 dark:text-gray-400">{{ $detail }}</p>
                    </div>
                    <dl class="mt-4 divide-y divide-gray-100 text-sm dark:divide-white/10">
                        @foreach ($rows as [$label, $amount])
                            <div class="flex flex-wrap items-center justify-between gap-2 py-2.5">
                                <dt class="text-gray-600 dark:text-gray-300">{{ $label }}</dt>
                                <dd class="font-medium tabular-nums">{{ $money($amount) }}</dd>
                            </div>
                        @endforeach
                    </dl>
                    @if ($loop->first)
                        <p class="mt-3 text-sm leading-relaxed text-gray-500 dark:text-gray-400">
                            Compras lançadas no período somam <strong>{{ $money($result['purchases']) }}</strong>.
                            Só o valor pago sai do caixa. O custo entra no resultado conforme a venda.
                        </p>
                    @elseif ($dre->itemsWithoutCost)
                        <p class="mt-3 text-sm text-warning-700 dark:text-warning-400" role="status">
                            {{ $dre->itemsWithoutCost }} {{ $dre->itemsWithoutCost === 1 ? 'item vendido sem custo registrado' : 'itens vendidos sem custo registrado' }}.
                            O lucro pode estar superestimado.
                        </p>
                    @endif
                </x-filament::section>
            @endforeach
        </div>
        <x-filament::section heading="Posição de hoje" description="Os saldos atuais e a previsão não mudam com o filtro de período.">
            <dl class="grid gap-5 sm:grid-cols-2 xl:grid-cols-4">
                @foreach (['Saldo das contas ativas' => $overview->totalBalance, 'A receber em aberto' => $overview->receivablesOutstanding,
                    'A pagar em aberto' => $overview->payablesOutstanding, 'Valor em estoque' => $result['inventory']] as $label => $value)
                    @if ($value !== null)
                        <div>
                            <dt class="text-sm text-gray-600 dark:text-gray-400">{{ $label }}</dt>
                            <dd class="mt-1 text-xl font-semibold tabular-nums">{{ $money($value) }}</dd>
                        </div>
                    @endif
                @endforeach
            </dl>
            <div class="mt-5 grid gap-5 rounded-xl bg-gray-50 p-4 md:grid-cols-2 dark:bg-white/5">
                <div>
                    <h3 class="font-semibold">Após pagar as contas até {{ $result['horizon']->format('d/m') }}</h3>
                    <p class="my-1 text-2xl font-semibold tabular-nums {{ $tone($result['afterBills']) }}">{{ $money($result['afterBills']) }}</p>
                    <p class="text-sm text-gray-600 dark:text-gray-400">
                        Desconta {{ $money($overview->payablesOverdue) }} em atraso e {{ $money($overview->upcomingPayables) }} a vencer.
                    </p>
                </div>
                <div>
                    <h3 class="font-semibold">Se receber o previsto</h3>
                    <p class="my-1 text-2xl font-semibold tabular-nums {{ $tone($result['projected']) }}">{{ $money($result['projected']) }}</p>
                    <p class="text-sm text-gray-600 dark:text-gray-400">
                        Inclui {{ $money($result['expected']) }} a receber de hoje até {{ $result['horizon']->format('d/m') }}. Valores já vencidos ficam de fora.
                    </p>
                </div>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
