<?php

namespace App\Services\Stock;

use App\DataTransferObjects\Financial\PayablePaymentData;
use App\Enums\CompanyPermission;
use App\Enums\ExpenseCategoryType;
use App\Enums\PayableOrigin;
use App\Enums\PaymentMethod;
use App\Enums\StockDocumentType;
use App\Models\Company;
use App\Models\ExpenseCategory;
use App\Models\FinancialAccount;
use App\Models\Payable;
use App\Models\StockDocument;
use App\Models\User;
use App\Services\Company\CompanyPermissionService;
use App\Services\Financial\ExpenseCategoryService;
use App\Services\Financial\PayablePaymentService;
use App\Services\Financial\PayableService;
use App\Support\CompanyDateTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PurchaseService
{
    public function __construct(
        private StockDocumentService $documents,
        private StockDocumentPostingService $posting,
        private CompanyPermissionService $permissions,
        private ExpenseCategoryService $categories,
        private PayableService $payables,
        private PayablePaymentService $payments,
    ) {}

    public function createAndPost(Company $company, User $user, array $header, array $items, array $payment, string $key): StockDocument
    {
        $this->authorizePurchaseFinance($company, $user);
        $this->validatePayment($company, $user, $payment);

        return DB::transaction(function () use ($company, $user, $header, $items, $payment, $key): StockDocument {
            // Serializa o primeiro cadastro de categoria e reenvios do mesmo formulário.
            Company::query()->lockForUpdate()->findOrFail($company->id);
            $header['reference_key'] = 'purchase:'.$key;
            $existing = StockDocument::query()->whereBelongsTo($company)
                ->where('reference_key', $header['reference_key'])->first();
            if ($existing) {
                return $existing;
            }

            $draft = $this->documents->createDraft($company, StockDocumentType::Purchase, $header, $items, $user);
            Gate::forUser($user)->authorize('post', $draft);
            $purchase = $this->posting->post($company, $draft, $user);
            $this->createPayable($company, $purchase, $user, $payment);

            return $purchase;
        }, 3);
    }

    public function regularize(Company $company, StockDocument $document, User $user, array $payment): Payable
    {
        $this->authorizePurchaseFinance($company, $user);
        $link = ($payment['mode'] ?? null) === 'link';
        if ($link) {
            abort_unless($this->permissions->allows($user, $company, CompanyPermission::ViewFinancial)
                && $this->permissions->allows($user, $company, CompanyPermission::EditPayables), 403);
            Validator::make($payment, ['payable_id' => ['required', 'integer']])->validate();
        } else {
            $this->validatePayment($company, $user, $payment);
        }

        return DB::transaction(function () use ($company, $document, $user, $payment, $link): Payable {
            Company::query()->lockForUpdate()->findOrFail($company->id);
            $purchase = StockDocument::query()->whereBelongsTo($company)->purchasesWithoutPayable()
                ->lockForUpdate()->find($document->getKey());

            if (! $purchase) {
                throw ValidationException::withMessages(['purchase' => 'A compra não está mais pendente de regularização.']);
            }

            Gate::forUser($user)->authorize('update', $purchase);

            if (! $link) {
                return $this->createPayable($company, $purchase, $user, $payment);
            }

            $payable = Payable::query()->linkableToPurchase($purchase)->lockForUpdate()->find($payment['payable_id']);
            if (! $payable) {
                throw ValidationException::withMessages(['payable_id' => 'Selecione uma despesa manual disponível, do mesmo valor e com fornecedor compatível.']);
            }

            $payable->update([
                'stock_document_id' => $purchase->id,
                'origin' => PayableOrigin::StockPurchase,
                'supplier_id' => $payable->supplier_id ?? $purchase->supplier_id,
                'expense_category_id' => $this->category($company)->id,
            ]);

            return $payable;
        }, 3);
    }

    private function authorizePurchaseFinance(Company $company, User $user): void
    {
        abort_unless($this->permissions->allows($user, $company, CompanyPermission::CreatePurchases)
            && $this->permissions->allows($user, $company, CompanyPermission::CreatePayables), 403);
    }

    private function validatePayment(Company $company, User $user, array $payment): void
    {
        $paid = ($payment['mode'] ?? null) === 'paid';
        $split = ($payment['mode'] ?? null) === 'installments';
        $now = CompanyDateTime::nowLocal($company);
        if ($paid) {
            abort_unless($this->permissions->allows($user, $company, CompanyPermission::RegisterFinancialPayments), 403);
        }

        Validator::make(['data' => ['payment' => $payment]], [
            'data.payment.mode' => ['required', Rule::in(['paid', 'deferred', 'installments'])],
            'data.payment.method' => $paid ? ['required', Rule::enum(PaymentMethod::class)] : ['exclude'],
            'data.payment.account_id' => $paid ? ['required', 'integer'] : ['exclude'],
            'data.payment.paid_at' => $paid ? ['required', 'date_format:Y-m-d', 'before_or_equal:'.$now->toDateString()] : ['exclude'],
            'data.payment.due_date' => $paid ? ['exclude'] : ['required', 'date_format:Y-m-d'],
            'data.payment.count' => $split ? ['required', 'integer', 'between:2,120'] : ['exclude'],
            'data.payment.interval' => $split ? ['required', 'integer', 'between:1,365'] : ['exclude'],
        ], [], [
            'data.payment.mode' => 'situação do pagamento', 'data.payment.method' => 'forma de pagamento',
            'data.payment.account_id' => 'conta financeira', 'data.payment.paid_at' => 'data do pagamento',
            'data.payment.due_date' => 'vencimento', 'data.payment.count' => 'número de parcelas',
            'data.payment.interval' => 'intervalo entre parcelas',
        ])->validate();
    }

    private function createPayable(Company $company, StockDocument $purchase, User $user, array $payment): Payable
    {
        $paid = $payment['mode'] === 'paid';
        $split = $payment['mode'] === 'installments';
        $date = CompanyDateTime::utcToLocal($company, $purchase->occurred_at)->toDateString();
        $payable = $this->payables->createFromStockPurchase($company, $purchase, $this->category($company), $user, [
            'issue_date' => $date,
            'competence_date' => $date,
            'first_due_date' => $paid ? $payment['paid_at'] : $payment['due_date'],
            'installment_count' => $split ? (int) $payment['count'] : 1,
            'installment_interval_days' => $split ? (int) $payment['interval'] : 30,
            'notes' => $purchase->notes,
        ]);

        if ($paid) {
            $account = FinancialAccount::query()->whereBelongsTo($company)->where('is_active', true)
                ->lockForUpdate()->find($payment['account_id']);
            if (! $account) {
                throw ValidationException::withMessages(['data.payment.account_id' => 'Selecione uma conta ativa desta empresa.']);
            }
            $paidAt = CompanyDateTime::nowLocal($company)->setDateFrom($payment['paid_at']);
            $this->payments->record($company, $payable->installments()->sole(), $account, $user, new PayablePaymentData(
                settledPrincipalAmount: $payable->total_amount,
                method: PaymentMethod::from($payment['method']),
                paidAt: $paidAt->utc(),
            ));
        }

        return $payable->refresh();
    }

    private function category(Company $company): ExpenseCategory
    {
        $type = ExpenseCategoryType::StockPurchase;
        $category = ExpenseCategory::query()->whereBelongsTo($company)->where('type', $type)
            ->where('is_active', true)->orderBy('id')->first();

        return $category ?? $this->categories->create($company, [
            'name' => $type->label(), 'type' => $type, 'is_active' => true,
        ]);
    }
}
