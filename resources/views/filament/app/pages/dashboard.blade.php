@php
    use App\Enums\PlatformInvoiceStatus;
    use App\Filament\App\Resources\Appointments\AppointmentResource;
    use App\Support\Branding;
    use App\Support\CompanyDateTime;

    $company = $dashboard['company'] ?? null;
    $cards = $dashboard['cards'] ?? [];
    $alerts = $dashboard['alerts'] ?? [];
    $agenda = $dashboard['agenda'] ?? collect();
    $sales = $dashboard['sales'] ?? collect();
    $noShows = $dashboard['noShows'] ?? null;

    $tone = fn (?string $color): string => 'agendaqui-dashboard-tone--'.($color ?: 'primary');
@endphp

@if(\Filament\Facades\Filament::getTenant()?->isTechnicalAssistance())
<div style="display:flex;flex-wrap:wrap;gap:12px;margin-bottom:24px">
    @if(\App\Filament\App\Resources\ServiceOrders\ServiceOrderResource::canCreate())
    <x-filament::button tag="a" href="{{ \App\Filament\App\Resources\ServiceOrders\ServiceOrderResource::getUrl('create') }}" icon="heroicon-o-plus">Receber aparelho</x-filament::button>
    @endif
    @if(\App\Filament\App\Resources\ServiceOrders\ServiceOrderResource::canViewAny())
    <x-filament::button tag="a" href="{{ \App\Filament\App\Resources\ServiceOrders\ServiceOrderResource::getUrl() }}" icon="heroicon-o-wrench-screwdriver">Ver consertos</x-filament::button>
    @endif
    @if(\App\Filament\App\Pages\PointOfSalePage::canAccess())
    <x-filament::button tag="a" href="{{ \App\Filament\App\Pages\PointOfSalePage::getUrl() }}" icon="heroicon-o-shopping-cart">Vender produto</x-filament::button>
    @endif
</div>
@endif

@once
    <style>
        .agendaqui-dashboard {
            display: flex;
            flex-direction: column;
            gap: 1.5rem;
        }

        .agendaqui-dashboard__header {
            display: flex;
            flex-direction: column;
            gap: 0.25rem;
        }

        .agendaqui-dashboard__welcome,
        .agendaqui-dashboard-invoice {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 0.75rem;
        }

        .agendaqui-dashboard-invoice {
            padding: 1rem;
            border-width: 1px;
            border-style: solid;
            border-radius: 0.75rem;
            font-size: 0.875rem;
            overflow-wrap: anywhere;
        }

        .agendaqui-dashboard-invoice__amount {
            margin-right: 0.5rem;
            font-size: 1.25rem;
            white-space: nowrap;
        }

        @media (max-width: 560px) {
            .agendaqui-dashboard-invoice > a {
                width: 100%;
            }
        }

        .agendaqui-dashboard__date {
            margin: 0;
            font-size: 0.875rem;
            color: rgb(100 116 139);
        }

        .agendaqui-dashboard__subtitle {
            margin: 0.25rem 0 0;
            color: rgb(71 85 105);
            font-size: 0.875rem;
        }

        .agendaqui-dashboard__title {
            margin: 0;
            font-size: 1.5rem;
            line-height: 2rem;
            font-weight: 650;
            letter-spacing: 0;
            color: rgb(15 23 42);
        }

        .agendaqui-dashboard__cards {
            display: grid;
            grid-template-columns: repeat(1, minmax(0, 1fr));
            gap: 1rem;
        }

        .agendaqui-dashboard-card,
        .agendaqui-dashboard-panel {
            border: 1px solid rgb(226 232 240);
            border-radius: 0.5rem;
            background: #fff;
            box-shadow: 0 1px 2px rgb(15 23 42 / 0.04);
        }

        .agendaqui-dashboard-card {
            display: block;
            padding: 1rem;
            text-decoration: none;
            transition: border-color 0.18s ease, box-shadow 0.18s ease, transform 0.18s ease;
        }

        .agendaqui-dashboard-card:hover {
            border-color: rgb(18 107 255 / 0.45);
            box-shadow: 0 8px 20px rgb(15 23 42 / 0.08);
            transform: translateY(-1px);
        }

        .agendaqui-dashboard-actions {
            display: grid;
            grid-template-columns: repeat(1, minmax(0, 1fr));
            gap: 0.75rem;
        }

        .agendaqui-dashboard-action {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            min-width: 0;
            padding: 0.875rem 1rem;
            border: 1px solid var(--dashboard-action-border, rgb(191 219 254));
            border-radius: 0.5rem;
            background: var(--dashboard-action-bg, rgb(239 246 255));
            color: rgb(15 23 42);
            text-decoration: none;
            transition: border-color 0.18s ease, background 0.18s ease, transform 0.18s ease;
        }

        .agendaqui-dashboard-action:hover {
            border-color: var(--dashboard-action-border-hover, rgb(18 107 255 / 0.55));
            background: var(--dashboard-action-bg-hover, rgb(219 234 254));
            transform: translateY(-1px);
        }

        .agendaqui-dashboard-action__icon {
            display: inline-flex;
            flex: 0 0 auto;
            align-items: center;
            justify-content: center;
            width: 2rem;
            height: 2rem;
            border-radius: 0.375rem;
            background: var(--dashboard-action-icon, #126bff);
            color: #fff;
            font-size: 1.25rem;
            line-height: 1;
        }

        .agendaqui-dashboard-action strong,
        .agendaqui-dashboard-action small {
            display: block;
        }

        .agendaqui-dashboard-action strong {
            font-size: 0.875rem;
            font-weight: 700;
        }

        .agendaqui-dashboard-action small {
            margin-top: 0.125rem;
            color: rgb(71 85 105);
            font-size: 0.75rem;
        }

        .agendaqui-dashboard-card__top,
        .agendaqui-dashboard-list__row {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 0.75rem;
        }

        .agendaqui-dashboard-card__label,
        .agendaqui-dashboard-card__description,
        .agendaqui-dashboard-list__description,
        .agendaqui-dashboard-list__meta,
        .agendaqui-dashboard-empty {
            color: rgb(100 116 139);
        }

        .agendaqui-dashboard-card__label {
            margin: 0;
            font-size: 0.875rem;
            font-weight: 600;
        }

        .agendaqui-dashboard-card__value {
            margin: 0.5rem 0 0;
            font-size: 1.5rem;
            line-height: 2rem;
            font-weight: 700;
            letter-spacing: 0;
            color: rgb(15 23 42);
        }

        .agendaqui-dashboard-card__description {
            margin: 0.75rem 0 0;
            font-size: 0.875rem;
        }

        .agendaqui-dashboard-chip,
        .agendaqui-dashboard-counter {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border: 1px solid;
            border-radius: 0.375rem;
            font-size: 0.75rem;
            font-weight: 650;
            white-space: nowrap;
        }

        .agendaqui-dashboard-chip {
            padding: 0.25rem 0.5rem;
        }

        .agendaqui-dashboard-counter {
            min-width: 2.5rem;
            padding: 0.25rem 0.75rem;
            font-size: 0.875rem;
        }

        .agendaqui-dashboard-tone--primary {
            border-color: var(--dashboard-tone-primary-border, rgb(191 219 254));
            background: var(--dashboard-tone-primary-bg, rgb(239 246 255));
            color: var(--dashboard-tone-primary-text, rgb(29 78 216));
        }

        .agendaqui-dashboard-tone--success {
            border-color: rgb(167 243 208);
            background: rgb(236 253 245);
            color: rgb(4 120 87);
        }

        .agendaqui-dashboard-tone--warning {
            border-color: rgb(254 240 138);
            background: rgb(254 252 232);
            color: rgb(161 98 7);
        }

        .agendaqui-dashboard-tone--danger {
            border-color: rgb(254 205 211);
            background: rgb(255 241 242);
            color: rgb(190 18 60);
        }

        .agendaqui-dashboard__main-grid {
            display: grid;
            grid-template-columns: minmax(0, 1fr);
            gap: 1.5rem;
        }

        .agendaqui-dashboard-panel {
            overflow: hidden;
        }

        .agendaqui-dashboard-panel__header {
            padding: 0.875rem 1rem;
            border-bottom: 1px solid rgb(241 245 249);
        }

        .agendaqui-dashboard-panel__title {
            margin: 0;
            font-size: 1rem;
            line-height: 1.5rem;
            font-weight: 650;
            color: rgb(15 23 42);
        }

        .agendaqui-dashboard-list {
            display: flex;
            flex-direction: column;
        }

        .agendaqui-dashboard-list__item {
            padding: 0.875rem 1rem;
            border-top: 1px solid rgb(241 245 249);
        }

        .agendaqui-dashboard-list__item:first-child {
            border-top: 0;
        }

        .agendaqui-dashboard-list__item--link {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            text-decoration: none;
        }

        .agendaqui-dashboard-list__item--link:hover {
            background: rgb(248 250 252);
        }

        .agendaqui-dashboard-list__title {
            margin: 0;
            font-size: 0.9375rem;
            font-weight: 650;
            color: rgb(15 23 42);
        }

        .agendaqui-dashboard-list__description {
            margin: 0.25rem 0 0;
            font-size: 0.875rem;
        }

        .agendaqui-dashboard-list__description--strong {
            color: rgb(71 85 105);
        }

        .agendaqui-dashboard-list__meta {
            margin: 0;
            font-size: 0.75rem;
        }

        .agendaqui-dashboard-list__amount {
            text-align: right;
            white-space: nowrap;
        }

        .agendaqui-dashboard-list__amount p {
            margin: 0;
            font-weight: 700;
            color: rgb(15 23 42);
        }

        .agendaqui-dashboard-list__amount span {
            font-size: 0.75rem;
            color: rgb(100 116 139);
        }

        .agendaqui-dashboard-empty {
            padding: 2rem 1rem;
            font-size: 0.875rem;
        }

        @media (min-width: 768px) {
            .agendaqui-dashboard-actions {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }

            .agendaqui-dashboard__cards {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (min-width: 1280px) {
            .agendaqui-dashboard__cards {
                grid-template-columns: repeat(4, minmax(0, 1fr));
            }

            .agendaqui-dashboard__main-grid {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }

            .agendaqui-dashboard-panel--wide {
                grid-column: span 2 / span 2;
            }
        }
    </style>
@endonce

<div class="agendaqui-dashboard">
    <div class="agendaqui-dashboard__welcome">
        <div class="agendaqui-dashboard__header">
            <p class="agendaqui-dashboard__date">Hoje, {{ $dashboard['dateLabel'] ?? now()->format('d/m/Y') }}</p>
            <h2 class="agendaqui-dashboard__title">Olá, {{ $userName }}.</h2>
            <p class="agendaqui-dashboard__subtitle">Aqui está o resumo da operação de hoje.</p>
        </div>
        @if ($subscriptionUrl)
            <x-filament::link :href="$subscriptionUrl.'#faturas'" icon="heroicon-o-document-text">
                Minhas faturas
            </x-filament::link>
        @endif
    </div>

    @if ($invoice)
        <section class="agendaqui-dashboard-invoice {{ $tone($invoice->status->color()) }}" aria-label="Fatura da assinatura">
            <div>
                <p>
                    <strong>Assinatura {{ Branding::name() }}</strong>
                    · Fatura {{ $invoice->number }}
                    <span class="agendaqui-dashboard-chip">{{ $invoice->status->label() }}</span>
                </p>
                <p>
                    <strong class="agendaqui-dashboard-invoice__amount">{{ $invoiceAmount }}</strong>
                    {{ $invoice->status === PlatformInvoiceStatus::Overdue ? 'Venceu em' : 'Vence em' }}
                    {{ CompanyDateTime::formatLocal($company, $invoice->due_at, 'd/m/Y') }}
                </p>
            </div>
            <x-filament::button tag="a" :href="$subscriptionUrl.'#pagamento'" icon="heroicon-o-credit-card">
                Ver fatura
            </x-filament::button>
        </section>
    @else
        @include('filament.hooks.trial-banner')
    @endif

    @if (! empty($personalTrainerSetup['steps']))
        <section class="agendaqui-dashboard-panel" aria-label="Configuração do personal trainer">
            <div class="agendaqui-dashboard-panel__header">
                <h3 class="agendaqui-dashboard-panel__title">Configure seus atendimentos</h3>
            </div>
            <div class="agendaqui-dashboard-list">
                @foreach ($personalTrainerSetup['steps'] as $step)
                    <a href="{{ $step['url'] }}" class="agendaqui-dashboard-list__item agendaqui-dashboard-list__item--link">
                        <div>
                            <p class="agendaqui-dashboard-list__title">{{ $step['complete'] ? '✓' : '○' }} {{ $step['label'] }}</p>
                            <p class="agendaqui-dashboard-list__description">{{ $step['description'] }}</p>
                        </div>
                    </a>
                @endforeach
                <div class="agendaqui-dashboard-list__item">
                    <div>
                        <p class="agendaqui-dashboard-list__title">Modelos de serviço</p>
                        <p class="agendaqui-dashboard-list__description">Informe preço e duração antes de salvar.</p>
                        @foreach ($personalTrainerSetup['templates'] as $template)
                            <a href="{{ $template['url'] }}">{{ $template['label'] }}</a>@if (! $loop->last)<span> · </span>@endif
                        @endforeach
                    </div>
                </div>
                @if ($personalTrainerSetup['booking_url'])
                    <a href="{{ $personalTrainerSetup['booking_url'] }}" class="agendaqui-dashboard-list__item agendaqui-dashboard-list__item--link" target="_blank" rel="noopener noreferrer">
                        <div><p class="agendaqui-dashboard-list__title">Abrir link de agendamento</p></div>
                    </a>
                @endif
            </div>
        </section>
    @endif

    @if (filled($dashboard['quickActions'] ?? []))
        <section class="agendaqui-dashboard-actions" aria-label="Ações rápidas">
            @foreach ($dashboard['quickActions'] as $action)
                <a href="{{ $action['url'] }}" class="agendaqui-dashboard-action">
                    <span class="agendaqui-dashboard-action__icon" aria-hidden="true">+</span>
                    <span>
                        <strong>{{ $action['label'] }}</strong>
                        <small>{{ $action['description'] }}</small>
                    </span>
                </a>
            @endforeach
        </section>
    @endif

    <div class="agendaqui-dashboard__cards">
        @foreach ($cards as $card)
            <a href="{{ $card['url'] }}" class="agendaqui-dashboard-card">
                <div class="agendaqui-dashboard-card__top">
                    <div>
                        <p class="agendaqui-dashboard-card__label">{{ $card['label'] }}</p>
                        <p class="agendaqui-dashboard-card__value">{{ $card['value'] }}</p>
                    </div>
                    <span class="agendaqui-dashboard-chip {{ $tone($card['color'] ?? 'primary') }}">ver</span>
                </div>
                <p class="agendaqui-dashboard-card__description">{{ $card['description'] }}</p>
            </a>
        @endforeach
    </div>

    @include('filament.app.partials.dashboard-retention', [
        'retention' => $dashboard['retention'] ?? null,
    ])

    <div class="agendaqui-dashboard__main-grid">
        <section class="agendaqui-dashboard-panel agendaqui-dashboard-panel--wide">
            <div class="agendaqui-dashboard-panel__header">
                <h3 class="agendaqui-dashboard-panel__title">Ações pendentes</h3>
            </div>
            <div class="agendaqui-dashboard-list">
                @forelse ($alerts as $alert)
                    <a href="{{ $alert['url'] }}" class="agendaqui-dashboard-list__item agendaqui-dashboard-list__item--link">
                        <div>
                            <p class="agendaqui-dashboard-list__title">{{ $alert['label'] }}</p>
                            <p class="agendaqui-dashboard-list__description">{{ $alert['description'] }}</p>
                        </div>
                        <span class="agendaqui-dashboard-counter {{ $tone($alert['color'] ?? 'primary') }}">
                            {{ $alert['count'] }}
                        </span>
                    </a>
                @empty
                    <div class="agendaqui-dashboard-empty">Nenhuma pendência crítica para agora.</div>
                @endforelse
            </div>
        </section>

        <section class="agendaqui-dashboard-panel">
            <div class="agendaqui-dashboard-panel__header">
                <h3 class="agendaqui-dashboard-panel__title">{{ $company?->isTechnicalAssistance() ? 'Consertos em andamento' : 'Agenda de hoje' }}</h3>
            </div>
            <div class="agendaqui-dashboard-list">
                @if($company?->isTechnicalAssistance())
                    @forelse($serviceOrderSummary ?? [] as $repair)
                        <a class="agendaqui-dashboard-list__item agendaqui-dashboard-list__item--link" href="{{ \App\Filament\App\Resources\ServiceOrders\ServiceOrderResource::getUrl('edit', ['record' => $repair]) }}">
                            <div>
                                <p class="agendaqui-dashboard-list__title">OS #{{ $repair->number }} · {{ $repair->device }}</p>
                                <p class="agendaqui-dashboard-list__description">{{ $repair->client->name }} · {{ \App\Models\ServiceOrder::STATUSES[$repair->status] }}</p>
                            </div>
                        </a>
                    @empty
                        <div class="agendaqui-dashboard-empty">Nenhum conserto em andamento.</div>
                    @endforelse
                @else
                @forelse ($agenda as $appointment)
                    <div class="agendaqui-dashboard-list__item">
                        <div class="agendaqui-dashboard-list__row">
                            <p class="agendaqui-dashboard-list__title">
                                {{ $company ? CompanyDateTime::formatLocal($company, $appointment->start_at, 'H:i') : $appointment->start_at?->format('H:i') }}
                            </p>
                            <span class="agendaqui-dashboard-list__meta">{{ $appointment->status->label() }}</span>
                        </div>
                        <p class="agendaqui-dashboard-list__description agendaqui-dashboard-list__description--strong">{{ $appointment->client_name_snapshot ?? $appointment->client?->name ?? \App\Support\CompanyTerminology::client($company) }}</p>
                        <p class="agendaqui-dashboard-list__meta">{{ $appointment->service_name_snapshot ?? $appointment->service?->name ?? 'Serviço' }}</p>
                    </div>
                @empty
                    <div class="agendaqui-dashboard-empty">Nenhum agendamento para hoje.</div>
                @endforelse
                @endif
            </div>
        </section>
    </div>

    @if ($noShows && $noShows['recent']->isNotEmpty())
        <section class="agendaqui-dashboard-panel">
            <div class="agendaqui-dashboard-panel__header agendaqui-dashboard-list__row">
                <h3 class="agendaqui-dashboard-panel__title">Clientes que não compareceram</h3>
                <x-filament::link :href="$noShows['url']">Ver relatório de faltas</x-filament::link>
            </div>
            <div class="agendaqui-dashboard-list">
                @foreach ($noShows['recent'] as $appointment)
                    <a href="{{ AppointmentResource::getUrl('view', ['record' => $appointment]) }}" class="agendaqui-dashboard-list__item agendaqui-dashboard-list__item--link">
                        <div>
                            <p class="agendaqui-dashboard-list__title">{{ $appointment->client?->name ?? $appointment->client_name_snapshot ?? 'Cliente removido' }}</p>
                            @if ($appointment->service_name_snapshot)
                                <p class="agendaqui-dashboard-list__description">{{ $appointment->service_name_snapshot }}</p>
                            @endif
                        </div>
                        <p class="agendaqui-dashboard-list__meta">{{ CompanyDateTime::formatLocal($company, $appointment->start_at) }}</p>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    <section class="agendaqui-dashboard-panel">
        <div class="agendaqui-dashboard-panel__header">
            <h3 class="agendaqui-dashboard-panel__title">Últimas vendas</h3>
        </div>
        <div class="agendaqui-dashboard-list">
            @forelse ($sales as $sale)
                <div class="agendaqui-dashboard-list__item agendaqui-dashboard-list__row">
                    <div>
                        <p class="agendaqui-dashboard-list__title">Venda #{{ $sale->getKey() }}</p>
                        <p class="agendaqui-dashboard-list__description">{{ $sale->client?->name ?? 'Cliente não informado' }}</p>
                    </div>
                    <div class="agendaqui-dashboard-list__amount">
                        <p>R$ {{ number_format((float) $sale->final_amount, 2, ',', '.') }}</p>
                        <span>{{ $sale->status->label() }}</span>
                    </div>
                </div>
            @empty
                <div class="agendaqui-dashboard-empty">Nenhuma venda recente.</div>
            @endforelse
        </div>
    </section>
</div>
