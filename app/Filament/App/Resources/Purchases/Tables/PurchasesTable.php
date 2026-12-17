<?php

namespace App\Filament\App\Resources\Purchases\Tables;

use App\Enums\PayableStatus;
use App\Enums\StockDocumentStatus;
use App\Filament\App\Pages\RegisterExpensePage;
use App\Filament\App\Resources\Concerns\StockDocumentItemPreview;
use App\Filament\App\Resources\Payables\PayableResource;
use App\Filament\App\Resources\Purchases\Schemas\PurchaseForm;
use App\Models\StockDocument;
use App\Services\Stock\PurchaseService;
use App\Services\Stock\StockDocumentService;
use App\Support\CompanyDateTime;
use App\Support\DecimalMoney;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class PurchasesTable
{
    public static function configure(Table $table): Table
    {
        $canRegularize = RegisterExpensePage::canAccess();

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
                Filter::make('withoutPayable')
                    ->label('Sem vínculo financeiro')
                    ->visible(fn (): bool => $canRegularize || PayableResource::canViewAny())
                    ->query(fn (Builder $query): Builder => $query->purchasesWithoutPayable()),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(StockDocumentStatus::options())
                    ->native(false),
            ])
            ->defaultSort('occurred_at', 'desc')
            ->recordActions([
                EditAction::make(),
                self::makeRegularizeAction($canRegularize),
                self::makeDeleteAction(),
            ])
            ->modifyQueryUsing(fn ($query) => $query->with(['supplier', 'creator', 'payable']));
    }

    private static function makeRegularizeAction(bool $canRegularize): Action
    {
        return Action::make('regularizeFinance')
            ->label('Regularizar financeiro')
            ->icon('heroicon-o-banknotes')
            ->color('warning')
            ->visible(fn (StockDocument $record): bool => $canRegularize && $record->isPosted() && ! $record->payable
                && bccomp(DecimalMoney::round($record->total_amount), '0', 2) > 0)
            ->modalHeading(fn (StockDocument $record): string => sprintf(
                'Regularizar compra de %s · %s',
                CompanyDateTime::utcToLocal(Filament::getTenant(), $record->occurred_at)->format('d/m/Y'),
                StockDocumentItemPreview::money($record->total_amount),
            ))
            ->modalDescription(fn (StockDocument $record): string => ($record->supplier ? $record->supplier->name.' · ' : '')
                .'O estoque já foi atualizado. Se a despesa já está no financeiro, use o vínculo com a despesa existente ou peça ajuda a quem pode editá-la.')
            ->modalSubmitActionLabel('Regularizar financeiro')
            ->schema(fn (StockDocument $record): array => PurchaseForm::paymentFields($record))
            ->action(function (StockDocument $record, array $data, Action $action): void {
                try {
                    app(PurchaseService::class)->regularize(Filament::getTenant(), $record, auth()->user(), $data);
                } catch (ValidationException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();
                    $action->halt();
                }

                Notification::make()->success()->title('Financeiro da compra regularizado')->send();
            });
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
