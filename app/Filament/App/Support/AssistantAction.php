<?php

namespace App\Filament\App\Support;

use App\Filament\App\Resources\Clients\ClientResource;
use App\Filament\App\Resources\Products\ProductResource;
use App\Filament\App\Resources\Purchases\PurchaseResource;

enum AssistantAction: string
{
    case Client = 'client';
    case Product = 'product';
    case Purchase = 'purchase';

    public function label(): string
    {
        return match ($this) {
            self::Client => 'Cadastrar cliente',
            self::Product => 'Cadastrar produto',
            self::Purchase => 'Lançar compra',
        };
    }

    public function example(): string
    {
        return match ($this) {
            self::Client => 'Cadastrar Ana Ribeiro, WhatsApp (00) 90000-0000.',
            self::Product => 'Cadastrar shampoo 300 ml para venda a R$ 39,90 por unidade.',
            self::Purchase => 'Registrar a compra de 12 shampoos de 300 ml a R$ 18 por unidade da Bela Distribuidora.',
        };
    }

    /** @return class-string<ClientResource|ProductResource|PurchaseResource> */
    public function resource(): string
    {
        return match ($this) {
            self::Client => ClientResource::class,
            self::Product => ProductResource::class,
            self::Purchase => PurchaseResource::class,
        };
    }

    public function isAllowed(): bool
    {
        return $this->resource()::canCreate();
    }
}
