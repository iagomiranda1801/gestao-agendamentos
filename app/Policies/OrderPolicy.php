<?php

namespace App\Policies;

use App\Enums\CompanyPermission;
use App\Enums\OrderStatus;
use App\Enums\SaleStatus;
use App\Models\Order;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyRecords;
use App\Policies\Concerns\AuthorizesOrdersAccess;
use App\Services\Orders\OrderSaleService;

class OrderPolicy
{
    use AuthorizesCompanyRecords;
    use AuthorizesOrdersAccess;

    public function viewAny(User $user): bool
    {
        return $this->userCanViewOrders($user);
    }

    public function viewKitchen(User $user): bool
    {
        return $this->userCanAccessKitchen($user);
    }

    public function view(User $user, Order $order): bool
    {
        return ! $order->trashed()
            && $this->recordBelongsToAccessibleTenant($user, $order->company)
            && $this->userCanViewOrders($user, $order->company);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Order $order): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $order->company)
            && $this->userCanAccessKitchen($user, $order->company);
    }

    public function delete(User $user, Order $order): bool
    {
        return ! $order->trashed()
            && in_array($order->status, [OrderStatus::Received, OrderStatus::Cancelled, OrderStatus::Completed], true)
            && $this->recordBelongsToAccessibleTenant($user, $order->company)
            && $this->viewDeleted($user)
            && ($order->sale_id === null || $order->sale?->status === SaleStatus::Cancelled);
    }

    public function viewDeleted(User $user): bool
    {
        return $this->viewAny($user)
            && $this->allowsOrderPermission($user, CompanyPermission::DeleteOrders);
    }

    public function cancelSaleAndDelete(User $user, Order $order): bool
    {
        return ! $order->trashed()
            && $order->status === OrderStatus::Completed
            && $order->sale_id !== null
            && $this->recordBelongsToAccessibleTenant($user, $order->company)
            && $this->viewDeleted($user)
            && OrderSaleService::canCancelForDeletion($order)
            && $user->can('cancel', $order->sale)
            && $user->can('delete', $order->sale->receivable);
    }

    public function restore(User $user, Order $order): bool
    {
        return $order->trashed()
            && $this->recordBelongsToAccessibleTenant($user, $order->company)
            && $this->viewDeleted($user);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function advance(User $user, Order $order): bool
    {
        return $this->update($user, $order);
    }

    public function cancel(User $user, Order $order): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $order->company)
            && $this->allowsOrderPermission($user, CompanyPermission::CancelOrders, $order->company);
    }

    public function operateFloor(User $user): bool
    {
        return $this->allowsOrderPermission($user, CompanyPermission::OperateFloor);
    }

    public function manageFloor(User $user, Order $order): bool
    {
        return $order->isFloorOrder()
            && $order->isOpen()
            && $this->recordBelongsToAccessibleTenant($user, $order->company)
            && $this->allowsOrderPermission($user, CompanyPermission::OperateFloor, $order->company);
    }

    public function cancelFloor(User $user, Order $order): bool
    {
        return $this->manageFloor($user, $order)
            && $this->allowsOrderPermission($user, CompanyPermission::CloseFloorTabs, $order->company);
    }

    public function printReceipt(User $user, Order $order): bool
    {
        if ($order->trashed() || ! $this->recordBelongsToAccessibleTenant($user, $order->company)) {
            return false;
        }

        if ($this->userCanViewOrders($user, $order->company)) {
            return true;
        }

        return $order->isFloorOrder()
            && $this->userCanAccessKitchen($user, $order->company);
    }
}
