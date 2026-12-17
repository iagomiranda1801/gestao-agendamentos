<?php

namespace App\Filament\App\Resources\Purchases\Tables;

use App\Enums\PayableStatus;
use App\Enums\StockDocumentStatus;
use App\Filament\App\Resources\Payables\PayableResource;
use App\Models\StockDocument;
use App\Services\Stock\StockDocumentService;
use App\Support\CompanyDateTime;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;

class PurchasesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('occurred_at')
                    ->label('Data')
                    ->timezone(fn (): string => CompanyDateTime::timezone(Filament::getTenant()))
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
                TextColumn::make('supplier.name')
                    ->label('Fornecedor')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('document_number')
                    ->label('Número')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('external_reference')
                    ->label('Referência externa')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (StockDocumentStatus $state): string => $state->label())
                    ->color(fn (StockDocumentStatus $state): string => match ($state) {
                        StockDocumentStatus::Draft => 'gray',
                        StockDocumentStatus::Posted => 'success',
                        StockDocumentStatus::Reversed => 'danger',
                    })
                    ->sortable(),
                TextColumn::make('payable.status')
                    ->visible(fn (): bool => PayableResource::canViewAny())
                    ->label('Pagamento')
                    ->placeholder('Sem conta')
                    ->badge()
                    ->formatStateUsing(fn (PayableStatus $state): string => $state->label())
                    ->color(fn (PayableStatus $state): string => match ($state) {
                        PayableStatus::Paid => 'success',
                        PayableStatus::Partial, PayableStatus::Open => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('total_amount')
                    ->label('Valor total')
                    ->money('BRL', locale: 'pt_BR', decimalPlaces: 2)
                    ->sortable(),
                TextColumn::make('creator.name')
                    ->label('Criado por')
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label('Cadastro')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(StockDocumentStatus::options())
                    ->native(false),
            ])
            ->defaultSort('occurred_at', 'desc')
            ->recordActions([
                EditAction::make(),
                self::makeDeleteAction(),
            ])
            ->modifyQueryUsing(fn ($query) => $query->with(['supplier', 'creator']));
    }

    private static function makeDeleteAction(): Action
    {
        return Action::make('deletePurchase')
            ->label('Excluir compra')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->authorize(fn (StockDocument $record): bool => auth()->user()?->can('delete', $record) ?? false)
            ->requiresConfirmation()
            ->modalHeading('Excluir compra')
            ->modalDescription(fn (StockDocument $record): string => $record->isDraft()
                ? 'O rascunho e seus itens serão excluídos.'
                : 'O estoque será estornado, a conta a pagar vinculada será cancelada se estiver em aberto, e a compra ficará no histórico como estornada.')
            ->modalSubmitActionLabel('Excluir compra')
            ->schema(fn (StockDocument $record): array => $record->isDraft() ? [] : [
                Textarea::make('reason')
                    ->label('Motivo da exclusão')
                    ->required()
                    ->maxLength(1000),
            ])
            ->action(function (StockDocument $record, array $data, Action $action): void {
                try {
                    app(StockDocumentService::class)->deletePurchase(
                        Filament::getTenant(),
                        $record,
                        auth()->user(),
                        $data['reason'] ?? null,
                    );
                } catch (ValidationException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();
                    $action->halt();
                }

                Notification::make()->success()->title('Compra excluída')->send();
            });
    }
}
