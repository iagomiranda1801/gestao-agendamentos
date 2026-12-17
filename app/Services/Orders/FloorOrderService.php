<?php

namespace App\Services\Orders;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\OrderChannel;
use App\Enums\OrderFulfillment;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Events\OrderCreated;
use App\Events\OrderStatusChanged;
use App\Models\Client;
use App\Models\Company;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\User;
use App\Services\Client\ClientService;
use App\Services\Company\CompanyModuleService;
use App\Services\Company\CompanyPermissionService;
use App\Support\PhoneNormalizer;
use App\Support\PublicBookingTextSanitizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FloorOrderService
{
    public const MAX_CHECKOUT_PAYMENTS = 20;

    public function __construct(
        protected CompanyModuleService $modules,
        protected OrderCatalogService $catalog,
        protected OrderPublicCodeGenerator $codes,
        protected OrderService $orders,
        protected OrderSaleService $orderSales,
        protected ClientService $clients,
        protected CompanyPermissionService $permissions,
    ) {}

    public function open(
        Company $company,
        DiningTable $table,
        User $user,
        ?string $guestName = null,
        ?string $notes = null,
        ?int $clientId = null,
        ?string $guestPhone = null,
    ): Order {
        $this->assertCompanyCanUseFloor($company);

        return DB::transaction(function () use ($company, $table, $user, $guestName, $notes, $clientId, $guestPhone): Order {
            /** @var DiningTable $lockedTable */
            $lockedTable = DiningTable::query()->whereKey($table->getKey())->lockForUpdate()->firstOrFail();
            $this->assertTableCanOpen($company, $lockedTable);

            $label = $lockedTable->displayLabel();
            $guest = PublicBookingTextSanitizer::clientName($guestName);
            $client = match (true) {
                $clientId !== null => $this->findFloorClient($company, $user, $clientId),
                $guestPhone !== null => $this->registerFloorClient($company, $user, $guest, $guestPhone),
                default => null,
            };

            $order = new Order([
                'number' => $this->nextNumber($company),
                'public_code' => $this->codes->generate($company),
                'status' => OrderStatus::Received,
                'fulfillment' => OrderFulfillment::DineIn,
                'channel' => OrderChannel::Floor,
                'customer_name' => $client?->name ?? $guest ?? $label,
                'customer_phone' => null,
                'customer_phone_normalized' => null,
                'subtotal_cents' => 0,
                'delivery_fee_cents' => 0,
                'total_cents' => 0,
                'notes' => PublicBookingTextSanitizer::clientNotes($notes),
                'received_at' => now(),
                'table_id' => $lockedTable->getKey(),
            ]);
            $order->company()->associate($company);
            $order->client()->associate($client);
            $order->openedBy()->associate($user);
            $order->save();

            $this->recordHistory($company, $order, null, OrderStatus::Received, $user);

            DB::afterCommit(fn () => event(new OrderCreated($order->fresh(['items', 'company', 'diningTable']) ?? $order)));

            return $order->fresh(['items', 'diningTable']) ?? $order;
        }, 3);
    }

    public function findFloorClient(Company $company, User $user, int $clientId): Client
    {
        abort_unless($this->permissions->allows($user, $company, CompanyPermission::ViewClients), 403);

        return Client::query()
            ->whereBelongsTo($company)
            ->where('is_active', true)
            ->find($clientId)
            ?? throw ValidationException::withMessages([
                'selectedClientId' => 'Cliente indisponível. Selecione outro cadastro.',
            ]);
    }

    protected function registerFloorClient(Company $company, User $user, ?string $name, string $phone): Client
    {
        abort_unless($this->permissions->allows($user, $company, CompanyPermission::CreateClients), 403);

        if ($name === null) {
            throw ValidationException::withMessages(['guestName' => 'Informe o nome do cliente.']);
        }

        $digits = PhoneNormalizer::normalize($phone);
        if ($digits === null
            || ! preg_match('/^[+0-9().\s-]{1,30}$/D', trim($phone))
            || ! preg_match('/^(?:55)?[1-9][0-9]9[0-9]{8}$/D', $digits)) {
            throw ValidationException::withMessages(['guestPhone' => 'Informe um celular válido com DDD.']);
        }

        // Serialize quick registrations in this company, including when the phone is new.
        Company::query()->whereKey($company->getKey())->lockForUpdate()->firstOrFail();
        $matches = Client::query()
            ->whereBelongsTo($company)
            ->whereIn('phone_normalized', PhoneNormalizer::candidates($digits))
            ->lockForUpdate()
            ->limit(2)
            ->get();

        if ($matches->isEmpty()) {
            return $this->clients->create($company, [
                'name' => $name,
                'phone' => $digits,
                'is_active' => true,
                'whatsapp_confirmation_opt_in' => false,
            ]);
        }

        $client = $matches->first();
        if ($matches->count() === 1
            && $client->is_active
            && $this->permissions->allows($user, $company, CompanyPermission::ViewClients)
            && Str::lower(Str::ascii(Str::squish($client->name))) === Str::lower(Str::ascii($name))) {
            return $client;
        }

        throw ValidationException::withMessages([
            'guestPhone' => 'Já existe um cadastro com esse celular. Confira o número ou busque o cliente existente.',
        ]);
    }

    public function addItem(
        Company $company,
        Order $order,
        int $productId,
        int $quantity,
        ?string $notes = null,
        ?int $variantId = null,
        ?User $user = null,
    ): Order {
        $this->assertCompanyCanUseFloor($company);

        return DB::transaction(function () use ($company, $order, $productId, $quantity, $notes, $variantId, $user): Order {
            $locked = $this->lockOpenFloorOrder($company, $order);
            $snapshot = $this->snapshotItem($company, $productId, $quantity, $notes, $variantId);
            $this->assertNotADoubleSubmit($locked, $snapshot);

            $item = new OrderItem($snapshot);
            $item->order()->associate($locked);
            $item->save();

            $this->recalculateTotals($locked);
            $this->returnToKitchen($company, $locked, $user);

            return $locked->fresh(['items', 'diningTable']) ?? $locked;
        });
    }

    public function removeItem(Company $company, Order $order, OrderItem $item): Order
    {
        $this->assertCompanyCanUseFloor($company);

        return DB::transaction(function () use ($company, $order, $item): Order {
            $locked = $this->lockOpenFloorOrder($company, $order);

            if ((int) $item->order_id !== (int) $locked->getKey()) {
                abort(404);
            }

            $item->delete();
            $this->recalculateTotals($locked);

            return $locked->fresh(['items', 'diningTable']) ?? $locked;
        });
    }

    /**
     * Ajusta a quantidade de uma linha da comanda (1 a 99). Para zerar, use removeItem.
     * Aumentar a quantidade devolve a comanda para a cozinha, como um item novo.
     */
    public function changeItemQuantity(Company $company, Order $order, OrderItem $item, int $quantity, ?User $user = null): Order
    {
        $this->assertCompanyCanUseFloor($company);

        if ($quantity < 1 || $quantity > 99) {
            throw ValidationException::withMessages([
                'quantity' => 'A quantidade deve ficar entre 1 e 99. Para tirar o item, remova a linha.',
            ]);
        }

        return DB::transaction(function () use ($company, $order, $item, $quantity, $user): Order {
            $locked = $this->lockOpenFloorOrder($company, $order);

            /** @var OrderItem $line */
            $line = OrderItem::query()
                ->whereKey($item->getKey())
                ->where('order_id', $locked->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $increased = $quantity > (int) $line->quantity;

            if ($quantity !== (int) $line->quantity) {
                $line->quantity = $quantity;
                $line->line_total_cents = (int) $line->unit_price_cents * $quantity;
                $line->save();

                $this->recalculateTotals($locked);

                if ($increased) {
                    $this->returnToKitchen($company, $locked, $user);
                }
            }

            return $locked->fresh(['items', 'diningTable']) ?? $locked;
        });
    }

    public function close(Company $company, Order $order, PaymentMethod|string $method, User $user, ?int $confirmedTotal = null): Order
    {
        $this->assertCompanyCanUseFloor($company);

        $paymentMethod = $method instanceof PaymentMethod
            ? $method
            : PaymentMethod::tryFrom((string) $method);

        if ($paymentMethod === null) {
            throw ValidationException::withMessages([
                'payment_method' => 'Escolha a forma de pagamento.',
            ]);
        }

        return $this->completeCheckout($company, $order, $user, $paymentMethod, null, $confirmedTotal);
    }

    public function closeWithPayments(Company $company, Order $order, array $payments, User $user, ?int $confirmedTotal = null): Order
    {
        $this->assertCompanyCanUseFloor($company);

        if (! array_is_list($payments) || count($payments) < 2 || count($payments) > self::MAX_CHECKOUT_PAYMENTS) {
            throw ValidationException::withMessages(['payments' => 'Informe de 2 a '.self::MAX_CHECKOUT_PAYMENTS.' pagamentos.']);
        }

        $entries = [];
        foreach ($payments as $payment) {
            if (
                ! is_array($payment)
                || ! is_string($payment['method'] ?? null)
                || PaymentMethod::tryFrom($payment['method']) === null
                || ! is_int($payment['amount_cents'] ?? null)
                || $payment['amount_cents'] < 1
            ) {
                throw ValidationException::withMessages(['payments' => 'Informe uma forma de pagamento e um valor positivo em cada parte.']);
            }

            $entries[] = ['method' => $payment['method'], 'amount_cents' => $payment['amount_cents']];
        }

        $methods = array_unique(array_column($entries, 'method'));
        $paymentMethod = count($methods) === 1 ? PaymentMethod::from($methods[0]) : null;

        return $this->completeCheckout($company, $order, $user, $paymentMethod, $entries, $confirmedTotal);
    }

    /** @param  list<array{method: string, amount_cents: int}>|null  $payments */
    protected function completeCheckout(Company $company, Order $order, User $user, ?PaymentMethod $paymentMethod, ?array $payments, ?int $confirmedTotal): Order
    {
        return DB::transaction(function () use ($company, $order, $paymentMethod, $payments, $user, $confirmedTotal): Order {
            $locked = $this->lockOpenFloorOrder($company, $order);
            $this->assertSameTable($order, $locked);
            $locked->loadCount('items');

            if ((int) $locked->items_count < 1) {
                throw ValidationException::withMessages([
                    'items' => 'Adicione ao menos um item antes de fechar a conta.',
                ]);
            }

            if ($confirmedTotal !== null && $locked->total_cents !== $confirmedTotal) {
                throw ValidationException::withMessages(['payments' => 'O total da comanda mudou. Volte e abra o fechamento novamente.']);
            }

            if ($payments !== null && array_sum(array_column($payments, 'amount_cents')) !== $locked->total_cents) {
                throw ValidationException::withMessages(['payments' => 'A soma dos pagamentos deve ser igual ao total da comanda.']);
            }

            $from = $locked->status;
            $locked->payment_method = $paymentMethod;
            $locked->floor_payments = $payments;
            $locked->status = OrderStatus::Completed;
            $locked->completed_at = now();
            $locked->save();

            $this->recordHistory($company, $locked, $from, OrderStatus::Completed, $user);
            $this->orderSales->syncFromCompletedOrder($company, $locked->fresh(['items.product', 'diningTable']) ?? $locked, $user);

            DB::afterCommit(fn () => event(new OrderStatusChanged(
                $locked->fresh(['items', 'company', 'diningTable']) ?? $locked,
                $from,
                OrderStatus::Completed,
            )));

            return $locked->fresh(['items', 'diningTable', 'sale']) ?? $locked;
        });
    }

    public function transfer(Company $company, Order $order, int $destinationId, User $user): Order
    {
        $this->assertCompanyCanUseFloor($company);
        $this->assertOpenFloorOrder($company, $order);

        if ($destinationId === $order->table_id) {
            throw ValidationException::withMessages(['table' => 'Escolha outra mesa.']);
        }

        return DB::transaction(function () use ($company, $order, $destinationId, $user): Order {
            $tables = DiningTable::query()
                ->where('company_id', $company->getKey())
                ->whereKey([$order->table_id, $destinationId])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()->keyBy('id');
            $source = $tables->get($order->table_id);
            $destination = $tables->get($destinationId);

            if ($source === null || $destination === null) {
                throw ValidationException::withMessages(['table' => 'Selecione uma mesa livre do salão.']);
            }

            $locked = $this->lockOpenFloorOrder($company, $order);
            $this->assertSameTable($order, $locked);
            $this->assertTableCanOpen($company, $destination);

            $history = $locked->table_transfers ?? [];
            $history[] = [
                'from_table_id' => $source->getKey(),
                'from_label' => $source->displayLabel(),
                'to_table_id' => $destination->getKey(),
                'to_label' => $destination->displayLabel(),
                'user_id' => $user->getKey(),
                'user_name' => $user->name,
                'transferred_at' => now()->toIso8601String(),
            ];

            if ($locked->client_id === null && $locked->customer_name === $source->displayLabel()) {
                $locked->customer_name = $destination->displayLabel();
            }

            $locked->table_transfers = $history;
            $locked->diningTable()->associate($destination);
            $locked->save();

            return $locked;
        }, 3);
    }

    protected function assertSameTable(Order $order, Order $locked): void
    {
        if ($locked->table_id !== $order->table_id) {
            throw ValidationException::withMessages(['table' => 'A comanda mudou de mesa. Abra a comanda na mesa atual.']);
        }
    }

    public function cancel(Company $company, Order $order, ?string $reason, User $user): Order
    {
        $this->assertCompanyCanUseFloor($company);
        $this->assertOpenFloorOrder($company, $order);

        $order->loadCount('items');
        $cleanReason = PublicBookingTextSanitizer::cancellationReason($reason);

        if ((int) $order->items_count > 0 && blank($cleanReason)) {
            throw ValidationException::withMessages([
                'cancel_reason' => 'Informe o motivo para cancelar uma comanda com itens.',
            ]);
        }

        return $this->orders->cancel(
            $company,
            $order,
            $cleanReason ?? 'Comanda encerrada sem consumo',
            $user,
        );
    }

    public function assertCompanyCanUseFloor(Company $company): void
    {
        if (! $company->is_active) {
            abort(404);
        }

        if (! $this->modules->hasModule($company, CompanyModule::Orders)) {
            abort(404);
        }
    }

    public function assertTableCanOpen(Company $company, DiningTable $table): void
    {
        $this->assertTableBelongsToCompany($company, $table);

        if (! $table->is_active) {
            throw ValidationException::withMessages([
                'table' => 'Esta mesa está inativa.',
            ]);
        }

        $open = Order::query()
            ->where('company_id', $company->getKey())
            ->where('table_id', $table->getKey())
            ->open()
            ->lockForUpdate()
            ->exists();

        if ($open) {
            throw ValidationException::withMessages([
                'table' => 'Esta mesa já tem uma comanda aberta.',
            ]);
        }
    }

    protected function assertTableBelongsToCompany(Company $company, DiningTable $table): void
    {
        if ((int) $table->company_id !== (int) $company->getKey()) {
            abort(404);
        }
    }

    protected function assertOpenFloorOrder(Company $company, Order $order): void
    {
        $this->orders->ensureBelongsToCompany($company, $order);

        if (! $order->isFloorOrder()) {
            throw ValidationException::withMessages([
                'order' => 'Só é possível alterar itens de uma comanda aberta no salão.',
            ]);
        }

        if (! $order->isOpen()) {
            throw ValidationException::withMessages([
                'order' => 'Esta comanda já foi encerrada.',
            ]);
        }
    }

    protected function lockOpenFloorOrder(Company $company, Order $order): Order
    {
        /** @var Order $locked */
        $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
        $this->assertOpenFloorOrder($company, $locked);

        return $locked;
    }

    /**
     * @return array{product_id: int, product_variant_id: int|null, name: string, variant_name: string|null, unit_price_cents: int, quantity: int, line_total_cents: int, notes: string|null}
     */
    protected function snapshotItem(Company $company, int $productId, int $quantity, ?string $notes, ?int $variantId): array
    {
        if ($productId < 1 || $quantity < 1) {
            throw ValidationException::withMessages([
                'items' => 'Escolha o produto e a quantidade.',
            ]);
        }

        if ($quantity > 99) {
            throw ValidationException::withMessages([
                'quantity' => 'Quantidade máxima por item é 99.',
            ]);
        }

        $product = $this->catalog->findSellable($company, $productId);

        if ($product === null) {
            throw ValidationException::withMessages([
                'product_id' => 'Este produto não está disponível para venda nesta empresa.',
            ]);
        }

        $variant = null;

        if ($product->hasActiveVariants()) {
            if ($variantId === null || $variantId < 1) {
                throw ValidationException::withMessages([
                    'variant_id' => "Escolha o tamanho de {$product->name}.",
                ]);
            }

            $variant = $this->catalog->findActiveVariant($product, $variantId);

            if ($variant === null) {
                throw ValidationException::withMessages([
                    'variant_id' => "Tamanho inválido para {$product->name}.",
                ]);
            }
        }

        $unitPrice = $this->catalog->unitPriceCents($product, $variant);

        if ($unitPrice < 1) {
            throw ValidationException::withMessages([
                'product_id' => "{$product->name} está sem preço de venda.",
            ]);
        }

        return [
            'product_id' => (int) $product->getKey(),
            'product_variant_id' => $variant !== null ? (int) $variant->getKey() : null,
            'name' => $this->catalog->snapshotName($product, $variant),
            'variant_name' => $variant?->name,
            'unit_price_cents' => $unitPrice,
            'quantity' => $quantity,
            'line_total_cents' => $unitPrice * $quantity,
            'notes' => PublicBookingTextSanitizer::sanitize($notes, 240),
        ];
    }

    /**
     * @param  array{product_id: int, product_variant_id: int|null, quantity: int, notes: string|null}  $snapshot
     */
    protected function assertNotADoubleSubmit(Order $order, array $snapshot): void
    {
        $fingerprint = sha1(implode('|', [
            $order->getKey(),
            $snapshot['product_id'],
            $snapshot['product_variant_id'] ?? 0,
            $snapshot['quantity'],
            (string) ($snapshot['notes'] ?? ''),
        ]));

        if (! Cache::add('floor-order-item:'.$fingerprint, 1, now()->addSeconds(2))) {
            throw ValidationException::withMessages([
                'items' => 'Este item acabou de ser lançado. Aguarde um instante para lançar de novo.',
            ]);
        }
    }

    protected function recalculateTotals(Order $order): void
    {
        $subtotal = (int) $order->items()->sum('line_total_cents');
        $order->subtotal_cents = $subtotal;
        $order->delivery_fee_cents = 0;
        $order->total_cents = $subtotal;
        $order->save();
    }

    protected function returnToKitchen(Company $company, Order $order, ?User $user): void
    {
        if (! in_array($order->status, [OrderStatus::Preparing, OrderStatus::Ready, OrderStatus::OutForDelivery], true)) {
            return;
        }

        $from = $order->status;
        $order->status = OrderStatus::Received;
        $order->save();
        $this->recordHistory($company, $order, $from, OrderStatus::Received, $user);

        DB::afterCommit(fn () => event(new OrderStatusChanged(
            $order->fresh(['items', 'company', 'diningTable']) ?? $order,
            $from,
            OrderStatus::Received,
        )));
    }

    protected function nextNumber(Company $company): int
    {
        $max = Order::withTrashed()
            ->where('company_id', $company->getKey())
            ->lockForUpdate()
            ->max('number');

        return ((int) $max) + 1;
    }

    protected function recordHistory(
        Company $company,
        Order $order,
        ?OrderStatus $from,
        OrderStatus $to,
        ?User $user,
    ): void {
        $history = new OrderStatusHistory([
            'from_status' => $from,
            'to_status' => $to,
        ]);
        $history->company()->associate($company);
        $history->order()->associate($order);

        if ($user !== null) {
            $history->user()->associate($user);
        }

        $history->save();
    }
}
