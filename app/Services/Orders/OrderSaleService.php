<?php

namespace App\Services\Orders;

use App\DataTransferObjects\Financial\PaymentData;
use App\Enums\CompanyModule;
use App\Enums\PaymentMethod;
use App\Enums\ProductType;
use App\Enums\ReceivableStatus;
use App\Enums\SaleItemType;
use App\Enums\SaleOrigin;
use App\Enums\SaleStatus;
use App\Models\Company;
use App\Models\FinancialAccount;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Sale;
use App\Models\User;
use App\Services\Company\CompanyModuleService;
use App\Services\Sales\SaleService;
use App\Support\Money;

class OrderSaleService
{
    public function __construct(
        protected CompanyModuleService $modules,
        protected SaleService $sales,
    ) {}

    public static function referenceKey(Order $order): string
    {
        return 'order:'.$order->getKey();
    }

    public static function canCancelForDeletion(Order $order): bool
    {
        $sale = $order->sale;
        $receivable = $sale?->receivable;

        return $sale !== null && $receivable !== null
            && $sale->company_id === $order->company_id
            && $receivable->company_id === $order->company_id
            && $sale->reference_key === self::referenceKey($order)
            && $sale->origin === ($order->isFloorOrder() ? SaleOrigin::FloorOrder : SaleOrigin::OnlineOrder)
            && $sale->status === SaleStatus::Completed
            && $receivable->status === ReceivableStatus::Open
            && $sale->cash_session_id === null && $receivable->attendance_id === null
            && empty($order->floor_payments)
            && $sale->paid_amount === '0.00' && $receivable->paid_amount === '0.00'
            && $sale->final_amount === Money::fromCents($order->total_cents)
            && $sale->outstanding_amount === $sale->final_amount
            && $receivable->original_amount === $sale->final_amount
            && $receivable->outstanding_amount === $sale->final_amount
            && ! ($sale->payments_exists ?? $sale->payments()->exists())
            && ! ($receivable->payments_exists ?? $receivable->payments()->exists())
            && ! ($sale->stock_document_exists ?? $sale->stockDocument()->exists())
            && ! ($sale->fiscal_documents_exists ?? $sale->fiscalDocuments()->exists())
            && ! ($receivable->asaas_charges_exists ?? $receivable->asaasCharges()->exists());
    }

    /**
     * Creates the PDV sale (and unpaid receivable) for a completed kitchen order
     * when the Sales module is enabled. Idempotent via orders.sale_id and sales.reference_key.
     */
    public function syncFromCompletedOrder(Company $company, Order $order, ?User $user): ?Sale
    {
        if ($order->sale_id !== null) {
            $existing = $order->sale ?? Sale::query()->whereKey($order->sale_id)->first();

            return $existing;
        }

        if (! $this->modules->hasModule($company, CompanyModule::Sales)) {
            return null;
        }

        if ($user === null) {
            return null;
        }

        $referenceKey = self::referenceKey($order);

        $existing = Sale::query()
            ->where('company_id', $company->getKey())
            ->where('reference_key', $referenceKey)
            ->first();

        if ($existing) {
            $order->forceFill(['sale_id' => $existing->getKey()])->save();

            return $existing;
        }

        $order->loadMissing(['items.product', 'diningTable']);

        $payments = $order->isFloorOrder() ? $this->floorPayments($company, $order) : [];

        $sale = $this->sales->complete($company, $user, [
            'origin' => $order->isFloorOrder() ? SaleOrigin::FloorOrder->value : SaleOrigin::OnlineOrder->value,
            'reference_key' => $referenceKey,
            'allow_unpaid' => $payments === [],
            'sold_at' => $order->completed_at ?? now(),
            'notes' => $this->saleNotes($order),
            'items' => $this->saleItems($order),
            'payments' => $payments,
        ]);

        $order->forceFill(['sale_id' => $sale->getKey()])->save();

        return $sale;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function saleItems(Order $order): array
    {
        $items = $order->items
            ->map(function (OrderItem $item) use ($order): array {
                $product = $item->product;
                $unitPrice = Money::fromCents((int) $item->unit_price_cents);
                $quantity = (string) $item->quantity;

                if (
                    $product !== null
                    && (int) $product->company_id === (int) $order->company_id
                    && $product->is_active
                    && $product->type === ProductType::Sale
                ) {
                    return [
                        'item_type' => SaleItemType::Product->value,
                        'product_id' => $product->getKey(),
                        'name' => (string) $item->name,
                        'quantity' => $quantity,
                        'unit_price' => $unitPrice,
                    ];
                }

                return [
                    'item_type' => SaleItemType::Custom->value,
                    'name' => (string) $item->name,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                ];
            })
            ->values()
            ->all();

        if ((int) $order->delivery_fee_cents > 0) {
            $items[] = [
                'item_type' => SaleItemType::Custom->value,
                'name' => 'Taxa de entrega',
                'quantity' => '1',
                'unit_price' => Money::fromCents((int) $order->delivery_fee_cents),
            ];
        }

        return $items;
    }

    /**
     * @return list<PaymentData>
     */
    protected function floorPayments(Company $company, Order $order): array
    {
        $entries = $order->floor_payments;
        if ($entries === null && $order->payment_method !== null && $order->total_cents > 0) {
            $entries = [['method' => $order->payment_method->value, 'amount_cents' => $order->total_cents]];
        }

        if (empty($entries)) {
            return [];
        }

        $account = FinancialAccount::query()
            ->where('company_id', $company->getKey())
            ->where('is_active', true)
            ->where('is_default_receipt_account', true)
            ->first();

        if ($account === null) {
            return [];
        }

        return array_map(
            fn (array $entry): PaymentData => new PaymentData(
                amount: Money::fromCents($entry['amount_cents']),
                feeAmount: '0.00',
                method: PaymentMethod::from($entry['method']),
                paidAt: $order->completed_at ?? now(),
                financialAccountId: (int) $account->getKey(),
                notes: 'Comanda '.$order->displayNumber(),
            ),
            $entries,
        );
    }

    protected function saleNotes(Order $order): string
    {
        if ($order->isFloorOrder()) {
            $lines = array_filter([
                'Comanda '.$order->displayNumber().' ('.$order->public_code.')',
                $order->diningTableLabel(),
                $order->customer_name,
                $order->payment_method?->label(),
            ]);

            if (filled($order->notes)) {
                $lines[] = (string) $order->notes;
            }

            return implode("\n", $lines);
        }

        $lines = [
            'Pedido online '.$order->displayNumber().' ('.$order->public_code.')',
            $order->fulfillment?->label().' — '.$order->customer_name.' — '.$order->customer_phone,
        ];

        $address = $order->formattedDeliveryAddress();

        if (filled($address)) {
            $lines[] = $address;
        }

        if (filled($order->notes)) {
            $lines[] = (string) $order->notes;
        }

        return implode("\n", array_filter($lines));
    }
}
