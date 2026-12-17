<?php

namespace App\Services\Orders;

use App\Enums\AdminAuditAction;
use App\Enums\SaleStatus;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\Sale;
use App\Models\User;
use App\Services\Admin\AdminAuditService;
use App\Services\Financial\ReceivableService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class OrderHistoryService
{
    public function __construct(
        private AdminAuditService $audit,
        private FloorOrderService $floor,
        private ReceivableService $receivables,
    ) {}

    public function delete(Order $order, User $user): bool
    {
        return DB::transaction(function () use ($order, $user): bool {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->getKey());
            Gate::forUser($user)->authorize('delete', $locked);

            // A venda também pode existir pela referência antes de sale_id ser preenchido.
            if (Sale::query()->where('company_id', $locked->company_id)
                ->where('reference_key', OrderSaleService::referenceKey($locked))
                ->where('status', '!=', SaleStatus::Cancelled)
                ->exists()) {
                throw ValidationException::withMessages(['sale' => 'Cancele a venda vinculada antes de excluir o pedido.']);
            }

            if (! $locked->delete()) {
                return false;
            }

            $this->record($locked, $user, AdminAuditAction::OrderDeleted);

            return true;
        });
    }

    public function cancelSaleAndDelete(Order $order, User $user): void
    {
        DB::transaction(function () use ($order, $user): void {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->getKey());
            $sale = $locked->sale()->where('company_id', $locked->company_id)->lockForUpdate()->firstOrFail();
            $receivable = $sale->receivable()->where('company_id', $locked->company_id)->lockForUpdate()->firstOrFail();

            // Revalida a operação com os três registros bloqueados, sem reutilizar os dados da tela.
            $locked->setRelation('sale', $sale);
            $sale->setRelation('receivable', $receivable);
            Gate::forUser($user)->authorize('cancelSaleAndDelete', $locked);

            if (Order::withTrashed()->where('sale_id', $sale->getKey())->whereKeyNot($locked->getKey())->exists()) {
                throw ValidationException::withMessages(['sale' => 'Esta venda está vinculada a outro pedido.']);
            }

            $cancellation = [
                'cancelled_by' => $user->getKey(),
                'cancelled_at' => now(),
                'cancellation_reason' => 'Exclusão do pedido de teste '.$locked->displayNumber(),
            ];
            $cancelled = $this->receivables->cancel($locked->company, $receivable);
            if (! $cancelled->isCancelled() || ! $cancelled->forceFill($cancellation)->save()) {
                throw ValidationException::withMessages(['receivable' => 'Não foi possível cancelar a conta a receber.']);
            }

            $saleCancelled = $sale->forceFill($cancellation + [
                'status' => SaleStatus::Cancelled,
                'outstanding_amount' => '0.00',
            ])->save();

            if (! $saleCancelled || ! $locked->delete()) {
                throw ValidationException::withMessages(['order' => 'Não foi possível excluir o pedido. A venda foi mantida.']);
            }

            $this->record($locked, $user, AdminAuditAction::OrderSaleCancelledAndOrderDeleted, [
                'sale_id' => $sale->getKey(),
                'receivable_id' => $receivable->getKey(),
                'amount' => $sale->final_amount,
                'reason' => $cancellation['cancellation_reason'],
            ]);
        }, 3);
    }

    public function restore(Order $order, User $user): bool
    {
        return DB::transaction(function () use ($order, $user): bool {
            $locked = Order::onlyTrashed()->lockForUpdate()->findOrFail($order->getKey());
            Gate::forUser($user)->authorize('restore', $locked);

            if ($locked->isFloorOrder() && $locked->isOpen()) {
                $table = DiningTable::query()->where('company_id', $locked->company_id)
                    ->lockForUpdate()->find($locked->table_id);

                if (! $table) {
                    throw ValidationException::withMessages(['table' => 'A mesa desta comanda não está mais disponível.']);
                }

                $this->floor->assertTableCanOpen($locked->company, $table);
            }

            if (! $locked->restore()) {
                return false;
            }

            $this->record($locked, $user, AdminAuditAction::OrderRestored);

            return true;
        }, 3);
    }

    private function record(Order $order, User $user, AdminAuditAction $action, array $metadata = []): void
    {
        $this->audit->record(
            $user, $action, $order,
            company: $order->company,
            subjectLabel: 'Pedido '.$order->displayNumber().' ('.$order->public_code.')',
            metadata: ['origin' => 'app_panel', 'status' => $order->status->value, ...$metadata],
        );
    }
}
