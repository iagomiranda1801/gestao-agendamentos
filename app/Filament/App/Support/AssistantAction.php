<?php

namespace App\Filament\App\Support;

use App\Filament\App\Pages\RegisterExpensePage;
use App\Filament\App\Resources\Clients\ClientResource;
use App\Filament\App\Resources\Products\ProductResource;
use App\Filament\App\Resources\Purchases\PurchaseResource;

enum AssistantAction: string
{
    case Client = 'client';
    case Product = 'product';
    case Purchase = 'purchase';
    case Expense = 'expense';

    public function label(): string
    {
        return match ($this) {
            self::Client => 'Cadastrar cliente',
            self::Product => 'Cadastrar produto',
            self::Purchase => 'Lançar compra',
            self::Expense => 'Registrar despesa',
        };
    }

    public function example(): string
    {
        return match ($this) {
            self::Client => 'Cadastrar Ana Ribeiro, WhatsApp (00) 90000-0000.',
            self::Product => 'Cadastrar shampoo 300 ml para venda a R$ 39,90 por unidade.',
            self::Expense => 'Registrar uma despesa de R$ 150 de energia elétrica com vencimento amanhã.',
            self::Purchase => 'Registrar a compra de 12 shampoos de 300 ml a R$ 18 por unidade da Bela Distribuidora.',
        };
    }

    /** @return class-string<ClientResource|ProductResource|PurchaseResource|RegisterExpensePage> */
    public function resource(): string
    {
        return match ($this) {
            self::Client => ClientResource::class,
            self::Product => ProductResource::class,
            self::Purchase => PurchaseResource::class,
            self::Expense => RegisterExpensePage::class,
        };
    }

    public function draftUrl(string $token): string
    {
        $params = ['assistant' => $token];

        return $this === self::Expense
            ? RegisterExpensePage::getUrl($params)
            : $this->resource()::getUrl('create', $params);
    }

    public function isAllowed(): bool
    {
        return $this === self::Expense ? RegisterExpensePage::canAccess() : $this->resource()::canCreate();
    }
}
