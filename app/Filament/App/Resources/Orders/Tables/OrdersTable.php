<?php

namespace App\Filament\App\Resources\Orders\Tables;

use App\Enums\OrderFulfillment;
use App\Enums\OrderStatus;
use App\Enums\SaleStatus;
use App\Models\Company;
use App\Models\Order;
use App\Services\Orders\OrderHistoryService;
use App\Support\CompanyDateTime;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class OrdersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('number')
                    ->label('Nº')
                    ->formatStateUsing(fn (Order $record): string => $record->displayNumber())
                    ->sortable()
                    ->searchable(),
                TextColumn::make('public_code')
                    ->label('Código')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('customer_name')
                    ->label('Cliente')
                    ->searchable(['customer_name', 'customer_phone', 'customer_phone_normalized'])
                    ->sortable(),
                TextColumn::make('fulfillment')
                    ->label('Tipo')
                    ->badge()
                    ->formatStateUsing(fn (OrderFulfillment $state): string => $state->label()),
                TextColumn::make('table_id')
                    ->label('Mesa')
                    ->placeholder('—')
                    ->formatStateUsing(fn (Order $record): string => $record->diningTableLabel() ?? '—'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (OrderStatus $state): string => $state->label())
                    ->color(fn (OrderStatus $state): string => $state->color()),
                TextColumn::make('total_cents')
                    ->label('Total')
                    ->formatStateUsing(fn (int $state): string => Money::formatCents($state))
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Recebido em')
                    ->formatStateUsing(function (Order $record): string {
                        /** @var Company $company */
                        $company = Filament::getTenant();

                        return $record->created_at
                            ? CompanyDateTime::formatLocal($company, $record->created_at)
                            : '—';
                    })
                    ->sortable(),
            ])
            ->filters([
                Filter::make('trashed')
                    ->label('Excluídos')
                    ->toggle()
                    ->visible(fn (): bool => auth()->user()?->can('viewDeleted', Order::class) ?? false)
                    ->baseQuery(fn (Builder $query): Builder => $query->onlyTrashed()),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(OrderStatus::options()),
                SelectFilter::make('fulfillment')
                    ->label('Tipo')
                    ->options(OrderFulfillment::options()),
                Filter::make('period')
                    ->label('Período')
                    ->schema([
                        DatePicker::make('from')->label('De'),
                        DatePicker::make('until')->label('Até'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['from'] ?? null, fn (Builder $q, $date): Builder => $q->whereDate('created_at', '>=', $date))
                            ->when($data['until'] ?? null, fn (Builder $q, $date): Builder => $q->whereDate('created_at', '<=', $date));
                    }),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                ViewAction::make(),
                Action::make('receipt')
                    ->label('Cupom')
                    ->icon('heroicon-o-printer')
                    ->url(function (Order $record): string {
                        /** @var Company $company */
                        $company = Filament::getTenant();

                        return route('orders.receipt', [
                            'company' => $company,
                            'order' => $record,
                        ]);
                    })
                    ->openUrlInNewTab()
                    ->visible(fn (Order $record): bool => auth()->user()?->can('printReceipt', $record) ?? false),
                DeleteAction::make()
                    ->label('Excluir')
                    ->authorize('delete')
                    ->modalHeading(fn (Order $record): string => 'Excluir pedido '.$record->displayNumber().'?')
                    ->modalDescription(fn (Order $record): string => ($record->isOpen()
                        ? 'O pedido sairá do histórico e da cozinha. '
                        : 'O pedido sairá do histórico. ').'Você poderá restaurá-lo pelo filtro Excluídos.')
                    ->modalSubmitActionLabel('Excluir pedido')
                    ->successNotificationTitle('Pedido excluído')
                    ->using(fn (Order $record): bool => self::changeHistory($record, restore: false)),
                Action::make('cancelSaleAndDelete')
                    ->label('Cancelar venda e excluir pedido')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->authorize('cancelSaleAndDelete')
                    ->requiresConfirmation()
                    ->modalHeading(fn (Order $record): string => 'Excluir pedido de teste '.$record->displayNumber().'?')
                    ->modalDescription(fn (Order $record): string => 'A venda #'.$record->sale_id.' de '.$record->formattedTotal()
                        .' e a conta a receber serão canceladas. Restaurar o pedido depois não reativa a venda nem a conta.')
                    ->modalSubmitActionLabel('Cancelar venda e excluir pedido')
                    ->action(function (Order $record, OrderHistoryService $history): void {
                        try {
                            $history->cancelSaleAndDelete($record, auth()->user());
                        } catch (ValidationException $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        }

                        Notification::make()->success()->title('Pedido excluído')
                            ->body('A venda e a conta a receber foram canceladas.')->send();
                    }),
                RestoreAction::make()
                    ->label('Restaurar')
                    ->authorize('restore')
                    ->modalHeading(fn (Order $record): string => 'Restaurar pedido '.$record->displayNumber().'?')
                    ->modalDescription(fn (Order $record): string => match (true) {
                        $record->sale?->status === SaleStatus::Cancelled => 'O pedido voltará ao histórico. A venda e a conta a receber continuarão canceladas.',
                        $record->isOpen() => 'O pedido voltará ao histórico e à cozinha como recebido.',
                        default => 'O pedido voltará ao histórico com o status original.',
                    })
                    ->modalSubmitActionLabel('Restaurar pedido')
                    ->successNotificationTitle('Pedido restaurado')
                    ->using(fn (Order $record): bool => self::changeHistory($record, restore: true)),
            ])
            ->searchable();
    }

    private static function changeHistory(Order $order, bool $restore): bool
    {
        $history = app(OrderHistoryService::class);

        try {
            return $restore
                ? $history->restore($order, auth()->user())
                : $history->delete($order, auth()->user());
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return false;
        }
    }
}
