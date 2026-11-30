@if (! empty($retention))
    <section class="agendaqui-dashboard-panel" aria-label="Clientes pra reconquistar" style="padding:1rem">
        <div class="agendaqui-dashboard-panel__header" style="display:flex;justify-content:space-between;align-items:center;gap:.5rem;padding:0 0 .75rem">
            <h3 class="agendaqui-dashboard-panel__title">Clientes pra reconquistar</h3>
            <a href="{{ $retention['url'] }}" style="font-size:.8rem;font-weight:600;color:rgb(18 107 255);text-decoration:none">Ver lista →</a>
        </div>
        @include('filament.app.partials.client-retention-summary', [
            'summary' => $retention['summary'],
            'minDays' => $retention['minDays'],
            'linkBase' => $retention['url'],
            'compact' => true,
        ])
    </section>
@endif
