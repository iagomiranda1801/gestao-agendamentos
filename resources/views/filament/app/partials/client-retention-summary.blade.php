@php
    /** @var array{total:int,bands:array<string,int>,monthly_revenue_at_risk:float,win_back_sent:int,win_back_returned:int} $summary */
    $bandStyles = [
        'late' => ['#b45309', '#fffbeb', '#fde68a'],
        'at_risk' => ['#b91c1c', '#fef2f2', '#fecaca'],
        'lost' => ['#475569', '#f8fafc', '#e2e8f0'],
    ];
    $compact = $compact ?? false;
@endphp

<div class="agendaqui-retention" style="display:flex;flex-direction:column;gap:.75rem">
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:.75rem">
        @foreach (\App\Enums\ClientRetentionBand::cases() as $band)
            @php([$fg, $bg, $border] = $bandStyles[$band->value])
            <a href="{{ $linkBase }}?faixa={{ $band->value }}"
               style="display:block;padding:.875rem 1rem;border:1px solid {{ $border }};border-radius:.5rem;background:{{ $bg }};text-decoration:none">
                <div style="font-size:.8rem;font-weight:600;color:{{ $fg }}">{{ $band->label() }}</div>
                <div style="font-size:1.6rem;font-weight:700;line-height:2rem;color:rgb(15 23 42)">{{ $summary['bands'][$band->value] ?? 0 }}</div>
                <div style="font-size:.75rem;color:rgb(100 116 139)">{{ $band->description() }}</div>
            </a>
        @endforeach
    </div>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:.75rem">
        <div style="padding:.75rem 1rem;border:1px solid rgb(226 232 240);border-radius:.5rem;background:#fff">
            <div style="font-size:.75rem;color:rgb(100 116 139)">Total sumidos</div>
            <div style="font-size:1.25rem;font-weight:700;color:rgb(15 23 42)">{{ $summary['total'] }}</div>
        </div>
        <div style="padding:.75rem 1rem;border:1px solid rgb(226 232 240);border-radius:.5rem;background:#fff">
            <div style="font-size:.75rem;color:rgb(100 116 139)">Gastavam por mês</div>
            <div style="font-size:1.25rem;font-weight:700;color:rgb(15 23 42)">R$ {{ number_format($summary['monthly_revenue_at_risk'], 2, ',', '.') }}</div>
        </div>
        <div style="padding:.75rem 1rem;border:1px solid rgb(226 232 240);border-radius:.5rem;background:#fff">
            <div style="font-size:.75rem;color:rgb(100 116 139)">Voltaram após reconquista (90 dias)</div>
            <div style="font-size:1.25rem;font-weight:700;color:rgb(21 128 61)">{{ $summary['win_back_returned'] }} <span style="font-size:.8rem;font-weight:500;color:rgb(100 116 139)">de {{ $summary['win_back_sent'] }}</span></div>
        </div>
    </div>
    @unless ($compact)
        <p style="margin:0;font-size:.75rem;color:rgb(100 116 139)">
            O ritmo de cada cliente é a média de dias entre as visitas, com mínimo de {{ $minDays }} dias. Clientes com horário futuro marcado ou inativos não entram.
        </p>
    @endunless
</div>
