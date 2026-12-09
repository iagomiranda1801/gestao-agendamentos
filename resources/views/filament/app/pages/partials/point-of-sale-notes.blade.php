<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <x-filament::input.wrapper>
        <textarea
            id="{{ $getId() }}"
            wire:model="{{ $getStatePath() }}"
            rows="2"
            class="block w-full rounded-lg bg-transparent px-3 py-2 text-sm focus:outline-none"
        ></textarea>
    </x-filament::input.wrapper>
</x-dynamic-component>
