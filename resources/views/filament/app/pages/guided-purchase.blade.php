@php
    use Filament\Support\Icons\Heroicon;

    $draft = $this->getRecord()->isDraft();
    $payable = $this->purchaseGuideActive && $this->canGeneratePayable();
    $targetId = $draft ? 'purchase-post' : ($payable ? 'purchase-payable' : null);
@endphp

<x-filament-panels::page>
    <div class="space-y-4" x-data
        x-on:form-guide-closed.window="
            const url = new URL(window.location.href);
            url.searchParams.delete('guia');
            window.history.replaceState(window.history.state, '', url);
        "
        @if ($this->purchaseGuideActive) data-form-guide="{{ $targetId }}" @endif
    >
        @if ($this->purchaseGuideActive)
            @include('filament.app.resources.partials.form-guide', [
                'guideLabel' => 'Guia de compra',
                'number' => $draft ? 7 : 8,
                'totalSteps' => 8,
                'heading' => $draft ? 'Confira e lance a compra' : 'Compra lançada no estoque',
                'instruction' => $draft
                    ? 'Se fez mudanças, salve o rascunho novamente. Clique em Lançar no topo da tela e confirme apenas quando quiser atualizar o estoque. Para desfazer será preciso estornar.'
                    : ($payable
                        ? 'Para registrar a dívida, clique em Gerar conta a pagar. Escolha a categoria, confira as datas, as parcelas e o primeiro vencimento. Evite registrar a mesma compra como despesa separada.'
                        : 'O lançamento já atualizou as quantidades em estoque. Não há uma nova conta a pagar disponível para gerar aqui.'),
                'jumpLabel' => 'Ver ação',
                'closeAction' => 'closePurchaseGuide',
            ])
        @elseif ($this->canGuidePurchase())
            <div class="flex justify-end">
                <x-filament::button size="sm" color="gray" outlined :icon="Heroicon::OutlinedAcademicCap" wire:click="startPurchaseGuide">Me guie na tela</x-filament::button>
            </div>
        @endif
        {{ $this->content }}
    </div>
</x-filament-panels::page>
