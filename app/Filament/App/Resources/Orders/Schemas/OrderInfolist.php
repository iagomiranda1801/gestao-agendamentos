<?php

namespace App\Filament\App\Resources\Orders\Schemas;

use App\Enums\OrderChannel;
use App\Enums\OrderFulfillment;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Company;
use App\Models\Order;
use App\Support\CompanyDateTime;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class OrderInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Pedido')->schema([
                TextEntry::make('number')
                    ->label('Número')
                    ->state(fn (Order $record): string => $record->displayNumber()),
                TextEntry::make('public_code')->label('Código público'),
                TextEntry::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (OrderStatus $state): string => $state->label())
                    ->color(fn (OrderStatus $state): string => $state->color()),
                TextEntry::make('fulfillment')
                    ->label('Tipo')
                    ->formatStateUsing(fn (OrderFulfillment $state): string => $state->label()),
                TextEntry::make('channel')
                    ->label('Origem')
                    ->formatStateUsing(fn (?OrderChannel $state): string => $state?->label() ?? 'Pedido online'),
                TextEntry::make('table_id')
                    ->label('Mesa')
                    ->placeholder('—')
                    ->state(fn (Order $record): ?string => $record->diningTableLabel()),
                TextEntry::make('payment_method')
                    ->label('Pagamento')
                    ->placeholder('—')
                    ->listWithLineBreaks()
                    ->state(fn (Order $record): array|string|null => $record->floor_payments
                        ? array_map(
                            fn (array $payment): string => PaymentMethod::from($payment['method'])->label()
                                .' · '.Money::formatCents($payment['amount_cents']),
                            $record->floor_payments,
                        )
                        : $record->payment_method?->label()),
                TextEntry::make('created_at')
                    ->label('Recebido em')
                    ->state(function (Order $record): string {
                        /** @var Company $company */
                        $company = Filament::getTenant();

                        return $record->created_at
                            ? CompanyDateTime::formatLocal($company, $record->created_at)
                            : '—';
                    }),
                TextEntry::make('total_cents')
                    ->label('Total')
                    ->state(fn (Order $record): string => Money::formatCents((int) $record->total_cents)),
                TextEntry::make('sale_id')
                    ->label('Venda')
                    ->placeholder('—')
                    ->state(fn (Order $record): ?string => $record->sale_id
                        ? '#'.$record->sale_id
                        : null),
                TextEntry::make('table_transfers')
                    ->label('Histórico de transferências')
                    ->listWithLineBreaks()
                    ->columnSpanFull()
                    ->visible(fn (Order $record): bool => filled($record->table_transfers))
                    ->state(function (Order $record): array {
                        /** @var Company $company */
                        $company = Filament::getTenant();

                        return array_map(
                            fn (array $transfer): string => $transfer['from_label'].' → '.$transfer['to_label']
                                .' · '.$transfer['user_name']
                                .' · '.CompanyDateTime::formatLocal($company, CarbonImmutable::parse($transfer['transferred_at'])),
                            array_reverse($record->table_transfers ?? []),
                        );
                    }),
            ])->columns(3),
            Section::make('Cliente')->schema([
                TextEntry::make('customer_name')->label('Nome'),
                TextEntry::make('customer_phone')->label('Telefone'),
                TextEntry::make('customer_email')->label('E-mail')->placeholder('—'),
                TextEntry::make('delivery_address')
                    ->label('Endereço')
                    ->state(fn (Order $record): string => $record->formattedDeliveryAddress() ?: '—')
                    ->columnSpanFull(),
                TextEntry::make('notes')->label('Observações')->placeholder('—')->columnSpanFull(),
                TextEntry::make('cancel_reason')->label('Motivo do cancelamento')->placeholder('—')->columnSpanFull(),
            ])->columns(2),
        ]);
    }
}
