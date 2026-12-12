<?php

namespace App\Filament\App\Pages;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\PaymentMethod;
use App\Filament\App\Concerns\RequiresCompanyModule;
use App\Filament\App\Concerns\RequiresCompanyPermission;
use App\Filament\App\Resources\DiningTables\DiningTableResource;
use App\Filament\Concerns\NotifiesValidationErrors;
use App\Models\Client;
use App\Models\Company;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Orders\DiningTableService;
use App\Services\Orders\FloorOrderService;
use App\Services\Orders\OrderCatalogService;
use App\Support\CurrentCompanyAccess;
use App\Support\Money;
use App\Support\PhoneNormalizer;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use UnitEnum;

class FloorServicePage extends Page
{
    use NotifiesValidationErrors;
    use RequiresCompanyModule;
    use RequiresCompanyPermission;

    protected static ?string $slug = 'comandas';

    protected static ?string $navigationLabel = 'Comandas';

    protected static ?string $title = 'Comandas';

    protected static string|UnitEnum|null $navigationGroup = 'Pedidos';

    protected static ?int $navigationSort = 9;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected string $view = 'filament.app.pages.floor-service';

    #[Locked]
    public ?int $floorTenantId = null;

    public ?int $selectedTableId = null;

    public string $guestName = '';

    public string $clientMode = 'guest';

    public string $clientSearch = '';

    public string $guestPhone = '';

    #[Locked]
    public ?int $selectedClientId = null;

    #[Locked]
    public string $selectedClientName = '';

    public string $productId = '';

    public string $variantId = '';

    public int $quantity = 1;

    public string $itemNotes = '';

    public string $paymentMethod = 'pix';

    public string $cancelReason = '';

    /** Filtro de área do salão (nome da mesa em minúsculas) ou "todas". */
    #[Url(as: 'area')]
    public string $areaFilter = self::AREA_ALL;

    public string $search = '';

    public string $categoryFilter = '';

    public string $newTableNumber = '';

    public string $newTableArea = '';

    public const AREA_ALL = 'todas';

    public const AREA_NONE = '__sem_area';

    protected static function requiredPermission(): CompanyPermission
    {
        return CompanyPermission::OperateFloor;
    }

    public static function canAccess(): bool
    {
        if (! static::tenantHasRequiredModule()) {
            return false;
        }

        return CurrentCompanyAccess::allows(CompanyPermission::OperateFloor);
    }

    public function boot(): void
    {
        $this->restoreFilamentTenantFromComponentState();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->floorTenantId = $this->tenantCompany()->getKey();
    }

    public function updatedProductId(): void
    {
        $this->variantId = '';
    }

    public function selectTable(int $tableId): void
    {
        $table = $this->findTable($tableId);
        $this->selectedTableId = (int) $table->getKey();
        $this->resetOpeningForm();
        $this->cancelReason = '';
        $this->search = '';
        $this->categoryFilter = '';
        $this->resetItemForm();
    }

    public function closeDrawer(): void
    {
        $this->selectedTableId = null;
        $this->resetOpeningForm();
        $this->cancelReason = '';
        $this->search = '';
        $this->categoryFilter = '';
        $this->resetItemForm();
    }

    public function setArea(string $area): void
    {
        $this->areaFilter = $area === '' ? self::AREA_ALL : $area;
    }

    public function setCategory(string $category): void
    {
        $this->categoryFilter = $this->categoryFilter === $category ? '' : $category;
    }

    /**
     * Toque num produto: sem tamanhos entra direto; com tamanhos abre a escolha.
     */
    public function pickProduct(int $productId): void
    {
        $product = collect($this->catalog())->firstWhere('id', $productId);

        if ($product === null) {
            return;
        }

        if ($product['variants'] !== []) {
            $this->productId = (string) $productId;
            $this->variantId = '';

            return;
        }

        $this->quickAdd($productId);
    }

    /**
     * Lança uma unidade. Se a linha igual já existe (mesmo produto/tamanho, sem observação),
     * soma na linha em vez de criar outra.
     */
    public function quickAdd(int $productId, ?int $variantId = null): void
    {
        $this->hasNotifiedValidationError = false;
        $order = $this->selectedOrder();
        $user = auth()->user();

        if ($order === null || $user === null) {
            return;
        }

        abort_unless($user->can('manageFloor', $order), 403);

        $notes = trim($this->itemNotes);
        $existing = $notes === '' ? $order->items->first(
            fn (OrderItem $item): bool => (int) $item->product_id === $productId
                && (int) ($item->product_variant_id ?? 0) === (int) ($variantId ?? 0)
                && blank($item->notes)
                && (int) $item->quantity < 99,
        ) : null;

        try {
            if ($existing !== null) {
                app(FloorOrderService::class)->changeItemQuantity(
                    $this->tenantCompany(),
                    $order,
                    $existing,
                    (int) $existing->quantity + 1,
                    $user,
                );
            } else {
                app(FloorOrderService::class)->addItem(
                    $this->tenantCompany(),
                    $order,
                    $productId,
                    1,
                    $notes,
                    $variantId,
                    $user,
                );
            }
        } catch (ValidationException $exception) {
            $this->notifyValidationException($exception);

            return;
        }

        $this->resetItemForm();
    }

    public function incrementItem(int $itemId): void
    {
        $this->shiftItemQuantity($itemId, 1);
    }

    public function decrementItem(int $itemId): void
    {
        $this->shiftItemQuantity($itemId, -1);
    }

    protected function shiftItemQuantity(int $itemId, int $delta): void
    {
        $this->hasNotifiedValidationError = false;
        $order = $this->selectedOrder();
        $user = auth()->user();

        if ($order === null || $user === null) {
            return;
        }

        abort_unless($user->can('manageFloor', $order), 403);

        $item = OrderItem::query()
            ->whereKey($itemId)
            ->where('order_id', $order->getKey())
            ->firstOrFail();

        $target = (int) $item->quantity + $delta;

        if ($target < 1 || $target > 99) {
            return;
        }

        try {
            app(FloorOrderService::class)->changeItemQuantity($this->tenantCompany(), $order, $item, $target, $user);
        } catch (ValidationException $exception) {
            $this->notifyValidationException($exception);
        }
    }

    public function createTable(): void
    {
        $this->hasNotifiedValidationError = false;

        abort_unless(DiningTableResource::canCreate(), 403);

        $company = $this->tenantCompany();
        $number = trim($this->newTableNumber);

        if ($number === '') {
            $number = (string) (((int) DiningTable::query()->where('company_id', $company->getKey())->max('number')) + 1);
        }

        try {
            $table = app(DiningTableService::class)->create($company, [
                'number' => (int) $number,
                'name' => $this->newTableArea,
            ]);
        } catch (ValidationException $exception) {
            $this->notifyValidationException($exception);

            return;
        }

        $this->newTableNumber = '';

        Notification::make()->success()->title('Mesa criada')->body($table->displayLabel())->send();
    }

    public function canCreateTable(): bool
    {
        return DiningTableResource::canCreate();
    }

    public function updatedClientMode(): void
    {
        $this->reset('clientSearch', 'guestPhone', 'selectedClientId', 'selectedClientName');
        $this->resetValidation();
    }

    /** @return Collection<int, Client> */
    public function matchingClients(): Collection
    {
        $search = trim(str_replace(['%', '_', '\\'], '', mb_substr($this->clientSearch, 0, 100)));
        if (mb_strlen($search) < 2 || ! CurrentCompanyAccess::allows(CompanyPermission::ViewClients)) {
            return collect();
        }

        $canViewContacts = CurrentCompanyAccess::allows(CompanyPermission::ViewClientContacts);
        $digits = PhoneNormalizer::normalize($search);
        $phones = $canViewContacts && strlen($digits ?? '') >= 10
            ? PhoneNormalizer::candidates($digits)
            : [];

        return Client::query()
            ->whereBelongsTo($this->tenantCompany())
            ->where('is_active', true)
            ->where(function (Builder $query) use ($search, $phones): void {
                $query->whereLike('name', '%'.$search.'%');
                if ($phones !== []) {
                    $query->orWhereIn('phone_normalized', $phones);
                }
            })
            ->orderBy('name')
            ->orderBy('id')
            ->limit(8)
            ->get($canViewContacts ? ['id', 'name', 'phone_normalized'] : ['id', 'name']);
    }

    public function selectOpeningClient(int $clientId): void
    {
        $this->hasNotifiedValidationError = false;
        $user = auth()->user();
        abort_unless($user?->can('operateFloor', Order::class), 403);

        try {
            $client = app(FloorOrderService::class)->findFloorClient($this->tenantCompany(), $user, $clientId);
        } catch (ValidationException $exception) {
            $this->notifyValidationException($exception);

            return;
        }

        $this->selectedClientId = (int) $client->getKey();
        $this->selectedClientName = $client->name;
        $this->resetValidation('selectedClientId');
    }

    public function clearOpeningClient(): void
    {
        $this->reset('clientSearch', 'selectedClientId', 'selectedClientName');
    }

    public function openTab(): void
    {
        $this->hasNotifiedValidationError = false;
        $table = $this->selectedTable();
        $user = auth()->user();

        if ($table === null || $user === null) {
            return;
        }

        abort_unless($user->can('operateFloor', Order::class), 403);

        $this->resetValidation();

        try {
            if ($this->clientMode === 'existing' && $this->selectedClientId === null) {
                throw ValidationException::withMessages(['selectedClientId' => 'Selecione um cliente para vincular à comanda.']);
            }

            app(FloorOrderService::class)->open(
                $this->tenantCompany(),
                $table,
                $user,
                $this->guestName,
                clientId: $this->clientMode === 'existing' ? $this->selectedClientId : null,
                guestPhone: $this->clientMode === 'new' ? $this->guestPhone : null,
            );
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->errors());
            $this->notifyValidationException($exception);

            return;
        }

        $this->resetOpeningForm();

        Notification::make()
            ->success()
            ->title('Comanda aberta')
            ->body($table->displayLabel())
            ->send();
    }

    public function addItem(): void
    {
        $this->hasNotifiedValidationError = false;
        $order = $this->selectedOrder();
        $user = auth()->user();

        if ($order === null || $user === null) {
            return;
        }

        abort_unless($user->can('manageFloor', $order), 403);

        try {
            app(FloorOrderService::class)->addItem(
                $this->tenantCompany(),
                $order,
                (int) $this->productId,
                max(1, (int) $this->quantity),
                $this->itemNotes,
                $this->variantId !== '' ? (int) $this->variantId : null,
                $user,
            );
        } catch (ValidationException $exception) {
            $this->notifyValidationException($exception);

            return;
        }

        $this->resetItemForm();

        Notification::make()->success()->title('Item lançado')->send();
    }

    public function removeItem(int $itemId): void
    {
        $this->hasNotifiedValidationError = false;
        $order = $this->selectedOrder();
        $user = auth()->user();

        if ($order === null || $user === null) {
            return;
        }

        abort_unless($user->can('manageFloor', $order), 403);

        $item = OrderItem::query()
            ->whereKey($itemId)
            ->where('order_id', $order->getKey())
            ->firstOrFail();

        try {
            app(FloorOrderService::class)->removeItem($this->tenantCompany(), $order, $item);
        } catch (ValidationException $exception) {
            $this->notifyValidationException($exception);

            return;
        }

        Notification::make()->success()->title('Item removido')->send();
    }

    public function closeTab(?int $orderId = null, ?int $confirmedTotal = null, ?array $payments = null): ?string
    {
        $this->hasNotifiedValidationError = false;
        $order = $this->selectedOrder();
        $user = auth()->user();

        if ($order === null || $user === null || ($orderId !== null && $order->getKey() !== $orderId)) {
            return 'Esta comanda saiu da mesa selecionada. Confira o mapa de mesas.';
        }

        abort_unless($user->can('manageFloor', $order), 403);

        try {
            $floor = app(FloorOrderService::class);
            $company = $this->tenantCompany();
            $closed = $payments === null
                ? $floor->close($company, $order, $this->paymentMethod, $user, $confirmedTotal)
                : $floor->closeWithPayments($company, $order, $payments, $user, $confirmedTotal);
        } catch (ValidationException $exception) {
            if ($orderId === null) {
                $this->notifyValidationException($exception);
            }

            return $this->validationErrorSummary($exception);
        }

        $url = $this->receiptUrl($closed, true);

        if ($url !== null) {
            $this->js('window.open('.json_encode($url).', "_blank", "noopener")');
        }

        Notification::make()
            ->success()
            ->title('Conta fechada')
            ->body('A mesa foi liberada.')
            ->send();

        $this->closeDrawer();

        return null;
    }

    public function transferTab(int $orderId, int $destinationId): ?string
    {
        $order = $this->selectedOrder();
        $user = auth()->user();

        if ($order === null || $user === null || $order->getKey() !== $orderId) {
            return 'Esta comanda saiu da mesa selecionada. Confira o mapa de mesas.';
        }

        abort_unless($user->can('manageFloor', $order), 403);

        try {
            $transferred = app(FloorOrderService::class)->transfer($this->tenantCompany(), $order, $destinationId, $user);
        } catch (ValidationException $exception) {
            return $this->validationErrorSummary($exception);
        }

        $this->selectTable($transferred->table_id);

        Notification::make()
            ->success()
            ->title('Comanda transferida')
            ->body($transferred->diningTableLabel())
            ->send();

        return null;
    }

    public function cancelTab(): void
    {
        $this->hasNotifiedValidationError = false;
        $order = $this->selectedOrder();
        $user = auth()->user();

        if ($order === null || $user === null) {
            return;
        }

        abort_unless($user->can('cancelFloor', $order), 403);

        try {
            app(FloorOrderService::class)->cancel(
                $this->tenantCompany(),
                $order,
                $this->cancelReason,
                $user,
            );
        } catch (ValidationException $exception) {
            $this->notifyValidationException($exception);

            return;
        }

        Notification::make()->success()->title('Comanda cancelada')->body('A mesa foi liberada.')->send();

        $this->closeDrawer();
    }

    public function areaKey(DiningTable $table): string
    {
        $name = trim((string) $table->name);

        return $name === '' ? self::AREA_NONE : mb_strtolower($name);
    }

    public function areaLabel(DiningTable $table): string
    {
        $name = trim((string) $table->name);

        return $name === '' ? 'Sem área' : $name;
    }

    /**
     * Áreas na ordem em que aparecem no mapa.
     *
     * @param  Collection<int, DiningTable>  $tables
     * @return array<string, string>
     */
    public function areas(Collection $tables): array
    {
        $areas = [];

        foreach ($tables as $table) {
            $areas[$this->areaKey($table)] ??= $this->areaLabel($table);
        }

        return $areas;
    }

    /**
     * @param  Collection<int, DiningTable>  $tables
     * @return array{free: int, busy: int, total_cents: int}
     */
    public function summary(Collection $tables): array
    {
        $busy = 0;
        $totalCents = 0;

        foreach ($tables as $table) {
            $order = $table->currentOrder();

            if ($order !== null) {
                $busy++;
                $totalCents += (int) $order->total_cents;
            }
        }

        return ['free' => $tables->count() - $busy, 'busy' => $busy, 'total_cents' => $totalCents];
    }

    public function elapsedLabel(Order $order): string
    {
        $since = $order->received_at ?? $order->created_at;

        if ($since === null) {
            return '';
        }

        $minutes = max(0, (int) floor($since->diffInMinutes(now(), true)));

        if ($minutes < 60) {
            return $minutes.' min';
        }

        $rest = $minutes % 60;

        return intdiv($minutes, 60).'h'.($rest > 0 ? str_pad((string) $rest, 2, '0', STR_PAD_LEFT) : '');
    }

    public function itemCount(Order $order): int
    {
        return (int) $order->items->sum('quantity');
    }

    /**
     * @return Collection<int, DiningTable>
     */
    public function floorTables(): Collection
    {
        return DiningTable::query()
            ->where('company_id', $this->tenantCompany()->getKey())
            ->active()
            ->with(['orders' => fn ($query) => $query->open()->with('items')->orderByDesc('id')])
            ->orderBy('sort_order')
            ->orderBy('number')
            ->get();
    }

    public function selectedTable(): ?DiningTable
    {
        if ($this->selectedTableId === null) {
            return null;
        }

        return DiningTable::query()
            ->where('company_id', $this->tenantCompany()->getKey())
            ->with(['orders' => fn ($query) => $query->open()->with('items')->orderByDesc('id')])
            ->find($this->selectedTableId);
    }

    public function selectedOrder(): ?Order
    {
        return $this->selectedTable()?->currentOrder();
    }

    /**
     * @return list<array{id: int, name: string, category: string, image: ?string, price: string, variants: list<array{id: int, name: string, price: string}>}>
     */
    public function catalog(): array
    {
        return app(OrderCatalogService::class)
            ->sellableProducts($this->tenantCompany())
            ->load('menuCategory')
            ->map(function ($product): array {
                return [
                    'id' => (int) $product->getKey(),
                    'name' => (string) $product->name,
                    'category' => (string) ($product->menuCategory?->name ?? $product->online_order_category ?? ''),
                    'image' => $product->imageUrl(),
                    'price' => Money::formatCents(app(OrderCatalogService::class)->displayPriceCents($product)),
                    'variants' => $product->activeVariants->map(fn ($variant): array => [
                        'id' => (int) $variant->getKey(),
                        'name' => (string) $variant->name,
                        'price' => Money::formatCents(app(OrderCatalogService::class)->unitPriceCents($product, $variant)),
                    ])->values()->all(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public function paymentOptions(): array
    {
        return PaymentMethod::options();
    }

    public function receiptUrl(?Order $order = null, bool $autoPrint = false): ?string
    {
        $order ??= $this->selectedOrder();

        if ($order === null) {
            return null;
        }

        $url = route('orders.receipt', [
            'company' => $this->tenantCompany(),
            'order' => $order,
        ]);

        return $autoPrint ? $url.'?imprimir=1' : $url;
    }

    public function tablesIndexUrl(): ?string
    {
        if (! DiningTableResource::canViewAny()) {
            return null;
        }

        return DiningTableResource::getUrl('index');
    }

    protected function findTable(int $tableId): DiningTable
    {
        return DiningTable::query()
            ->where('company_id', $this->tenantCompany()->getKey())
            ->whereKey($tableId)
            ->firstOrFail();
    }

    protected function resetOpeningForm(): void
    {
        $this->reset('guestName', 'clientMode');
        $this->updatedClientMode();
    }

    protected function resetItemForm(): void
    {
        $this->productId = '';
        $this->variantId = '';
        $this->quantity = 1;
        $this->itemNotes = '';
    }

    protected function tenantCompany(): Company
    {
        $this->restoreFilamentTenantFromComponentState();

        $tenant = Filament::getTenant();

        abort_unless($tenant instanceof Company, 403);

        return $tenant;
    }

    protected function restoreFilamentTenantFromComponentState(): void
    {
        $current = Filament::getTenant();

        if ($current instanceof Company) {
            $this->floorTenantId = (int) $current->getKey();

            return;
        }

        if ($this->floorTenantId === null) {
            return;
        }

        $user = auth()->user();
        $company = Company::query()->find($this->floorTenantId);

        if (! $company instanceof Company || $user === null || ! $user->canAccessTenant($company)) {
            return;
        }

        Filament::setTenant($company, isQuiet: true);
    }

    protected static function requiredCompanyModule(): CompanyModule
    {
        return CompanyModule::Orders;
    }
}
