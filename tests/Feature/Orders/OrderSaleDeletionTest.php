<?php

namespace Tests\Feature\Orders;

use App\Enums\AdminAuditAction;
use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\OrderFulfillment;
use App\Enums\ReceivableStatus;
use App\Enums\SaleStatus;
use App\Filament\App\Resources\Orders\Pages\ListOrders;
use App\Models\AdminAuditLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\StockDocument;
use App\Services\Admin\AdminAuditService;
use App\Services\Orders\OrderHistoryService;
use App\Services\Orders\OrderService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CreatesOrderFixtures;
use Tests\TestCase;

class OrderSaleDeletionTest extends TestCase
{
    use CreatesOrderFixtures;

    private function completedOrder(): Order
    {
        $setup = $this->createRestaurantSetup([
            'enabled_modules' => [CompanyModule::Orders->value, CompanyModule::Sales->value, CompanyModule::Finance->value],
        ]);
        $company = $setup['company'];
        $user = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($user, $company);
        $orders = app(OrderService::class);
        $order = $orders->createPublic($company, [
            'items' => [['product_id' => $setup['burger']->id, 'quantity' => 2]],
            'fulfillment' => OrderFulfillment::Pickup,
            'customer_name' => 'Pedido teste',
            'customer_phone' => '34988887777',
        ]);
        while ($order->canAdvance()) {
            $order = $orders->advance($company, $order, $user);
        }

        return $order->fresh(['sale.receivable']);
    }

    public function test_confirmation_cancels_both_balances_and_restoring_only_restores_the_order(): void
    {
        $order = $this->completedOrder();
        $sale = $order->sale;
        $receivable = $sale->receivable;
        Livewire::test(ListOrders::class)
            ->assertTableActionHidden('delete', $order)
            ->mountTableAction('cancelSaleAndDelete', $order)
            ->assertMountedActionModalSee(['R$ 50,00', 'não reativa a venda'])
            ->callMountedTableAction()
            ->assertNotified('Pedido excluído')
            ->assertCanNotSeeTableRecords([$order]);

        $this->assertSoftDeleted($order);
        $this->assertSame(SaleStatus::Cancelled, $sale->refresh()->status);
        $this->assertSame(ReceivableStatus::Cancelled, $receivable->refresh()->status);
        foreach ([$sale, $receivable] as $record) {
            $this->assertSame('0.00', $record->outstanding_amount);
            $this->assertSame(auth()->id(), $record->cancelled_by);
            $this->assertNotNull($record->cancelled_at);
            $this->assertStringContainsString($order->displayNumber(), $record->cancellation_reason);
        }
        $log = AdminAuditLog::where('action', AdminAuditAction::OrderSaleCancelledAndOrderDeleted)->sole();
        $this->assertSame(auth()->id(), $log->actor_id);
        $this->assertSame($order->id, $log->subject_id);
        $this->assertSame($sale->id, $log->metadata['sale_id']);
        $this->assertSame($receivable->id, $log->metadata['receivable_id']);

        Livewire::test(ListOrders::class)
            ->filterTable('trashed')
            ->assertTableActionHidden('cancelSaleAndDelete', $order)
            ->callTableAction('restore', $order);
        $this->assertNotSoftDeleted($order);
        $this->assertSame(SaleStatus::Cancelled, $sale->refresh()->status);
        $this->assertSame(ReceivableStatus::Cancelled, $receivable->refresh()->status);
    }

    public function test_an_audit_failure_rolls_back_all_three_changes(): void
    {
        $order = $this->completedOrder();
        $sale = $order->sale;
        $receivable = $sale->receivable;
        $this->mock(AdminAuditService::class)->shouldReceive('record')->once()
            ->andThrow(new RuntimeException('Falha de auditoria'));

        try {
            app(OrderHistoryService::class)->cancelSaleAndDelete($order, auth()->user());
            $this->fail('A operação deveria ter falhado.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Falha de auditoria', $exception->getMessage());
        }

        $this->assertNotSoftDeleted($order);
        $this->assertSame(SaleStatus::Completed, $sale->refresh()->status);
        $this->assertSame(ReceivableStatus::Open, $receivable->refresh()->status);
        $this->assertSame('50.00', $receivable->outstanding_amount);
        $this->assertSame('50.00', $sale->outstanding_amount);
    }

    public static function blockers(): array
    {
        return [
            ['payment'], ['stock'], ['fiscal'], ['asaas'], ['wrong_reference'], ['no_sale_permission'], ['no_finance_permission'],
        ];
    }

    #[DataProvider('blockers')]
    public function test_protected_sales_are_blocked_in_the_table_and_rechecked_on_write(string $blocker): void
    {
        $order = $this->completedOrder();
        $sale = $order->sale;
        $receivable = $sale->receivable;
        $user = auth()->user();
        $this->assertTrue($user->can('cancelSaleAndDelete', $order));
        match ($blocker) {
            'payment' => Payment::factory()->create([
                'company_id' => $order->company_id, 'receivable_id' => $receivable->id, 'attendance_id' => null,
            ]),
            'stock' => StockDocument::factory()->forCompany($order->company)->posted()->create(['sale_id' => $sale->id]),
            'fiscal' => $sale->fiscalDocuments()->create([
                'company_id' => $order->company_id, 'type' => 'nfe', 'environment' => 'sandbox',
                'status' => 'pending', 'amount' => 50, 'reference' => Str::uuid(),
            ]),
            'asaas' => DB::table('asaas_charges')->insert([
                'company_id' => $order->company_id, 'receivable_id' => $receivable->id,
                'asaas_customer_id' => 'test', 'billing_type' => 'PIX', 'value' => 50, 'due_date' => today(),
            ]),
            'wrong_reference' => $sale->update(['reference_key' => 'order:9999']),
            'no_sale_permission', 'no_finance_permission' => $order->company->users()->updateExistingPivot($user, [
                'access_version' => CompanyPermission::ACCESS_VERSION,
                'permissions' => [
                    CompanyPermission::ViewOrders->value, CompanyPermission::DeleteOrders->value,
                    CompanyPermission::ViewReceivables->value,
                    $blocker === 'no_sale_permission' ? CompanyPermission::ManageReceivables->value : CompanyPermission::CancelSales->value,
                ],
            ]),
        };
        Livewire::test(ListOrders::class)->assertTableActionHidden('cancelSaleAndDelete', $order);
        try {
            app(OrderHistoryService::class)->cancelSaleAndDelete($order, $user);
            $this->fail('A exclusão deveria ter sido bloqueada.');
        } catch (AuthorizationException) {
            $this->assertNotSoftDeleted($order);
            $this->assertSame(SaleStatus::Completed, $sale->refresh()->status);
            $this->assertSame(ReceivableStatus::Open, $receivable->refresh()->status);
        }
    }
}
