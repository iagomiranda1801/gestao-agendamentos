<div class="space-y-3">
    <div class="grid gap-4 sm:grid-cols-2">
        <x-filament::section heading="Faltas no período">
            <p class="text-3xl font-bold">{{ $summary['absences'] }}</p>
        </x-filament::section>
        <x-filament::section heading="Clientes que faltaram">
            <p class="text-3xl font-bold">{{ $summary['clients'] }}</p>
        </x-filament::section>
    </div>
    <p class="text-sm text-gray-600 dark:text-gray-300">
        Cada linha representa uma falta. O relatório considera apenas agendamentos marcados como
        “Não compareceu”, pela data e hora agendada. Para registrar uma falta, abra o agendamento
        e use “Marcar como não compareceu”. Os totais e o CSV acompanham os filtros e a busca.
    </p>
</div>
