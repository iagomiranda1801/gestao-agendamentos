<x-filament-panels::page>
    {{ $this->form }}

    <x-filament::section heading="Simular uma resposta">
        <form wire:submit="simulate" class="flex flex-wrap items-end gap-3">
            <div class="min-w-56 flex-1">
                <label for="beauty-preview" class="mb-2 block text-sm font-medium">Mensagem da cliente</label>
                <x-filament::input.wrapper>
                    <x-filament::input id="beauty-preview" type="text" wire:model="previewInput" placeholder="Digite um número ou escreva uma mensagem" />
                </x-filament::input.wrapper>
            </div>
            <x-filament::button type="submit" color="gray">Simular</x-filament::button>
        </form>

        @if (filled($previewMenu))
            <div class="mt-4 space-y-3">
                <div class="whitespace-pre-wrap rounded-lg bg-gray-50 p-4 text-sm dark:bg-white/5">{{ $previewMenu }}</div>
                @if (filled($previewReply))
                    <div class="whitespace-pre-wrap rounded-lg bg-gray-50 p-4 text-sm dark:bg-white/5">{{ $previewReply }}</div>
                @endif
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
