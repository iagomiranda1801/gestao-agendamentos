<?php

namespace Tests\Feature\Orders;

use App\Enums\AdminAuditAction;
use App\Enums\CompanyPermission;
use App\Enums\CompanyRole;
use App\Enums\OrderFulfillment;
use App\Enums\OrderStatus;
use App\Enums\SaleStatus;
use App\Filament\App\Resources\Orders\Pages\ListOrders;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\Sale;
use App\Services\Orders\FloorOrderService;
use App\Services\Orders\OrderHistoryService;
use App\Services\Orders\OrderSaleService;
use App\Services\Orders\OrderService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\CreatesOrderFixtures;
use Tests\TestCase;

class OrderHistoryTest extends TestCase
{
    use CreatesOrderFixtures;

    public function test_manager_can_delete_and_restore_an_order_with_its_items_and_history(): void
    {
        $setup = $this->createRestaurantSetup();
        $company = $setup['company'];
        $manager = $this->createCompanyUser($company, role: CompanyRole::Manager);
        $this->authenticateForAppTenant($manager, $company);
        $order = app(OrderService::class)->createPublic($company, [
            'items' => [['product_id' => $setup['burger']->id, 'quantity' => 1]],
            'fulfillment' => OrderFulfillment::Pickup,
            'customer_name' => 'Pedido teste',
            'customer_phone' => '34988887777',
        ]);

        Livewire::test(ListOrders::class)
            ->assertTableActionVisible('delete', $order)
            ->assertTableActionHidden('restore', $order)
            ->mountTableAction('delete', $order)
            ->assertMountedActionModalSee('Excluir pedido '.$order->displayNumber())
            ->callMountedTableAction()
            ->assertCanNotSeeTableRecords([$order]);

        $this->assertSoftDeleted($order);
        $this->assertDatabaseHas('admin_audit_logs', [
            'company_id' => $company->id, 'subject_id' => $order->id,
            'actor_id' => $manager->id, 'action' => AdminAuditAction::OrderDeleted->value,
        ]);

        Livewire::test(ListOrders::class)
            ->filterTable('trashed')
            ->assertCanSeeTableRecords([$order])
            ->assertTableActionHidden('view', $order)
            ->assertTableActionHidden('receipt', $order)
            ->assertTableActionHidden('delete', $order)
            ->callTableAction('restore', $order)
            ->assertCanNotSeeTableRecords([$order]);

        $this->assertNotSoftDeleted($order);
        $this->assertSame(OrderStatus::Received, $order->refresh()->status);
        $this->assertCount(1, $order->items);
        $this->assertCount(1, $order->statusHistories);
        $this->assertDatabaseHas('admin_audit_logs', [
            'company_id' => $company->id, 'subject_id' => $order->id,
            'actor_id' => $manager->id, 'action' => AdminAuditAction::OrderRestored->value,
        ]);
    }

    public function test_receptionist_cannot_delete_or_access_deleted_orders(): void
    {
        $company = $this->createRestaurantSetup()['company'];
        $user = $this->createCompanyUser($company, role: CompanyRole::Receptionist);
        $this->authenticateForAppTenant($user, $company);
        $order = Order::factory()->forCompany($company)->create();
        $deleted = Order::factory()->forCompany($company)->trashed()->create();

        Livewire::test(ListOrders::class)
            ->assertTableActionHidden('delete', $order)
            ->assertTableFilterHidden('trashed')
            ->assertCanNotSeeTableRecords([$deleted]);
        $this->assertFalse($user->can('restore', $deleted));
        $this->expectException(AuthorizationException::class);
        app(OrderHistoryService::class)->delete($order, $user);
    }

    public function test_explicit_permissions_do_not_inherit_deletion_from_the_role(): void
    {
        $company = $this->createRestaurantSetup()['company'];
        $user = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($user, $company);
        $order = Order::factory()->forCompany($company)->create();
        $company->users()->updateExistingPivot($user, [
            'access_version' => CompanyPermission::ACCESS_VERSION,
            'permissions' => [CompanyPermission::ViewOrders->value, CompanyPermission::CancelOrders->value],
        ]);
        $this->assertTrue($user->can('cancel', $order));
        $this->assertFalse($user->can('delete', $order));
        $this->assertFalse($user->can('viewDeleted', Order::class));
    }

    public function test_deletion_checks_tenant_status_and_active_sales_again_before_writing(): void
    {
        $foreign = Order::factory()->create();
        $company = $this->createRestaurantSetup()['company'];
        $user = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($user, $company);
        $order = Order::factory()->forCompany($company)->create();
        $this->assertFalse($user->can('delete', $foreign), 'Outra empresa');
        foreach (OrderStatus::cases() as $status) {
            $order->update(['status' => $status]);
            $this->assertSame(
                in_array($status, [OrderStatus::Received, OrderStatus::Completed, OrderStatus::Cancelled], true),
                $user->can('delete', $order),
            );
        }

        $order->update(['status' => OrderStatus::Completed]);
        $sale = Sale::factory()->forCompany($company)->create(['reference_key' => OrderSaleService::referenceKey($order)]);
        Livewire::test(ListOrders::class)
            ->callTableAction('delete', $order)
            ->assertNotified('Cancele a venda vinculada antes de excluir o pedido.');
        $this->assertNotSoftDeleted($order);
        $order->update(['sale_id' => $sale->id]);
        $this->assertFalse($user->can('delete', $order), 'Venda ativa');
        Livewire::test(ListOrders::class)->assertTableActionHidden('delete', $order);
        $sale->update(['status' => SaleStatus::Cancelled]);
        $this->assertTrue($user->can('delete', $order->refresh()));
        $sale->update(['status' => SaleStatus::Completed]);

        $this->expectException(AuthorizationException::class);
        app(OrderHistoryService::class)->delete($order, $user);
    }

    public function test_restoring_open_tab_cannot_displace_another_tab_or_reuse_its_number(): void
    {
        $company = $this->createRestaurantSetup()['company'];
        $user = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($user, $company);
        $table = DiningTable::factory()->forCompany($company)->create();
        $floor = app(FloorOrderService::class);
        $history = app(OrderHistoryService::class);
        $original = $floor->open($company, $table, $user);
        $history->delete($original, $user);
        $current = $floor->open($company, $table, $user);
        $this->assertSame($original->number + 1, $current->number);

        Livewire::test(ListOrders::class)
            ->filterTable('trashed')
            ->assertCanNotSeeTableRecords([$current])
            ->callTableAction('restore', $original)
            ->assertNotified('Esta mesa já tem uma comanda aberta.');
        $this->assertSoftDeleted($original);
        $this->assertTrue($current->is($table->currentOrder()));
    }

    public function test_public_checkout_keeps_deleted_numbers_and_rejects_replayed_submissions(): void
    {
        $setup = $this->createRestaurantSetup();
        $company = $setup['company'];
        $user = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($user, $company);
        $orders = app(OrderService::class);
        $data = [
            'items' => [['product_id' => $setup['burger']->id, 'quantity' => 1]],
            'fulfillment' => OrderFulfillment::Pickup,
            'customer_name' => 'Pedido teste',
            'customer_phone' => '34988887777',
        ];
        $first = $orders->createPublic($company, $data + ['idempotency_key' => 'test-1']);
        app(OrderHistoryService::class)->delete($first, $user);
        $second = $orders->createPublic($company, $data + ['idempotency_key' => 'test-2']);
        $this->assertSame($first->number + 1, $second->number);

        $this->expectException(ValidationException::class);
        $orders->createPublic($company, $data + ['idempotency_key' => 'test-1']);
    }
}
