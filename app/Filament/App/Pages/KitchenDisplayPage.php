<?php

namespace App\Filament\App\Pages;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\OrderFulfillment;
use App\Enums\OrderStatus;
use App\Filament\App\Concerns\RequiresCompanyModule;
use App\Filament\App\Concerns\RequiresCompanyPermission;
use App\Models\Company;
use App\Models\Order;
use App\Services\Orders\OrderService;
use App\Support\CurrentCompanyAccess;
use App\Support\Segment;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use UnitEnum;

class KitchenDisplayPage extends Page
{
    use RequiresCompanyModule;
    use RequiresCompanyPermission;

    protected static ?string $slug = 'cozinha';

    protected static ?string $navigationLabel = 'Cozinha';

    protected static ?string $title = 'Cozinha';

    protected static string|UnitEnum|null $navigationGroup = 'Pedidos';

    protected static ?int $navigationSort = 10;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFire;

    protected string $view = 'filament.app.pages.kitchen-display';

    public const FULFILLMENT_FILTER_ALL = 'todos';

    public ?int $cancelingOrderId = null;

    public string $cancelReason = '';

    #[Url(as: 'tipo')]
    public string $fulfillmentFilter = self::FULFILLMENT_FILTER_ALL;

    #[Locked]
    public ?int $kitchenTenantId = null;

    /**
     * @var Collection<int, Order>|null
     */
    protected ?Collection $activeKitchenOrdersCache = null;

    protected static function requiredPermission(): CompanyPermission
    {
        return CompanyPermission::KitchenOrders;
    }

    public static function canAccess(): bool
    {
        if (! static::tenantHasRequiredModule()) {
            return false;
        }

        return CurrentCompanyAccess::allows(CompanyPermission::KitchenOrders)
            || CurrentCompanyAccess::allows(CompanyPermission::OperateFloor);
    }

    public function boot(): void
    {
        $this->restoreFilamentTenantFromComponentState();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->kitchenTenantId = $this->tenantCompany()->getKey();
        $this->fulfillmentFilter = $this->normalizeFulfillmentFilter($this->fulfillmentFilter);
    }

    public function updatedFulfillmentFilter(mixed $value): void
    {
        $this->fulfillmentFilter = $this->normalizeFulfillmentFilter(is_string($value) ? $value : '');
    }

    public function setFulfillmentFilter(string $filter): void
    {
        $this->fulfillmentFilter = $this->normalizeFulfillmentFilter($filter);
    }

    public function selectedFulfillment(): ?OrderFulfillment
    {
        return OrderFulfillment::tryFrom($this->normalizeFulfillmentFilter($this->fulfillmentFilter));
    }

    /**
     * @return list<OrderStatus>
     */
    public function visibleKitchenColumns(): array
    {
        return OrderStatus::visibleKitchenColumns($this->selectedFulfillment());
    }

    /**
     * @return list<array{value: string, label: string, count: int}>
     */
    public function fulfillmentTabs(): array
    {
        $orders = $this->activeKitchenOrders();

        $tabs = [
            [
                'value' => self::FULFILLMENT_FILTER_ALL,
                'label' => 'Todos',
                'count' => $orders->count(),
            ],
        ];

        foreach ([OrderFulfillment::Delivery, OrderFulfillment::Pickup, OrderFulfillment::DineIn] as $fulfillment) {
            $tabs[] = [
                'value' => $fulfillment->value,
                'label' => $fulfillment->label(),
                'count' => $orders
                    ->filter(fn (Order $order): bool => $order->fulfillment === $fulfillment)
                    ->count(),
            ];
        }

        return $tabs;
    }

    /**
     * @return Collection<string, Collection<int, Order>>
     */
    public function kitchenOrders(): Collection
    {
        $orders = $this->activeKitchenOrders();
        $fulfillment = $this->selectedFulfillment();

        if ($fulfillment !== null) {
            $orders = $orders
                ->filter(fn (Order $order): bool => $order->fulfillment === $fulfillment)
                ->values();
        }

        return collect($this->visibleKitchenColumns())
            ->mapWithKeys(fn (OrderStatus $status): array => [
                $status->value => $orders
                    ->filter(fn (Order $order): bool => $this->orderMatchesKitchenStatus($order, $status))
                    ->values(),
            ]);
    }

    public function advanceOrder(int $orderId): void
    {
        $order = $this->findTenantOrder($orderId);
        $user = auth()->user();

        abort_unless($user !== null && $user->can('advance', $order), 403);

        app(OrderService::class)->advance($this->tenantCompany(), $order, $user);
        $this->forgetActiveKitchenOrders();

        Notification::make()
            ->success()
            ->title('Pedido atualizado')
            ->body($order->fresh()?->displayNumber().' agora está '.$order->fresh()?->status?->label())
            ->send();
    }

    public function startCancel(int $orderId): void
    {
        $order = $this->findTenantOrder($orderId);
        abort_unless(auth()->user()?->can('cancel', $order) ?? false, 403);

        $this->cancelingOrderId = $orderId;
        $this->cancelReason = '';
    }

    public function confirmCancel(): void
    {
        if ($this->cancelingOrderId === null) {
            return;
        }

        $this->validate([
            'cancelReason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $order = $this->findTenantOrder($this->cancelingOrderId);
        $user = auth()->user();

        abort_unless($user !== null && $user->can('cancel', $order), 403);

        app(OrderService::class)->cancel($this->tenantCompany(), $order, $this->cancelReason, $user);
        $this->forgetActiveKitchenOrders();

        $this->cancelingOrderId = null;
        $this->cancelReason = '';

        Notification::make()
            ->success()
            ->title('Pedido cancelado')
            ->send();
    }

    public function dismissCancel(): void
    {
        $this->cancelingOrderId = null;
        $this->cancelReason = '';
    }

    protected function findTenantOrder(int $orderId): Order
    {
        $company = $this->tenantCompany();

        return Order::query()
            ->where('company_id', $company->getKey())
            ->whereKey($orderId)
            ->firstOrFail();
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        $this->restoreFilamentTenantFromComponentState();

        $url = $this->publicOrderingUrl();

        if ($url === null) {
            return [];
        }

        return [
            Action::make('openPublicLink')
                ->label('Link público')
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->url($url)
                ->openUrlInNewTab()
                ->color('gray'),
        ];
    }

    public function publicOrderingUrl(): ?string
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company || blank($tenant->slug)) {
            return null;
        }

        if (! $tenant->orderSetting?->online_ordering_enabled) {
            return null;
        }

        return Segment::route($tenant, 'public.orders.show', ['company' => $tenant->slug]);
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
            $this->kitchenTenantId = (int) $current->getKey();

            return;
        }

        if ($this->kitchenTenantId === null) {
            return;
        }

        $user = auth()->user();
        $company = Company::query()->find($this->kitchenTenantId);

        if (! $company instanceof Company || $user === null || ! $user->canAccessTenant($company)) {
            return;
        }

        Filament::setTenant($company, isQuiet: true);
    }

    /**
     * @return Collection<int, Order>
     */
    protected function activeKitchenOrders(): Collection
    {
        if ($this->activeKitchenOrdersCache !== null) {
            return $this->activeKitchenOrdersCache;
        }

        $company = $this->tenantCompany();

        return $this->activeKitchenOrdersCache = Order::query()
            ->where('company_id', $company->getKey())
            ->whereIn('status', array_map(
                fn (OrderStatus $status): string => $status->value,
                OrderStatus::kitchenColumns(),
            ))
            ->whereHas('items')
            ->with(['items', 'diningTable'])
            ->orderBy('created_at')
            ->get();
    }

    protected function forgetActiveKitchenOrders(): void
    {
        $this->activeKitchenOrdersCache = null;
    }

    protected function normalizeFulfillmentFilter(string $value): string
    {
        if ($value === self::FULFILLMENT_FILTER_ALL || OrderFulfillment::tryFrom($value) !== null) {
            return $value;
        }

        return self::FULFILLMENT_FILTER_ALL;
    }

    protected function orderMatchesKitchenStatus(Order $order, OrderStatus $status): bool
    {
        $current = $order->status;

        if ($current === $status) {
            return true;
        }

        $currentValue = $current instanceof OrderStatus
            ? $current->value
            : (is_string($current) ? $current : null);

        return $currentValue === $status->value;
    }

    protected static function requiredCompanyModule(): CompanyModule
    {
        return CompanyModule::Orders;
    }
}
