<?php

namespace App\Services\Stock;

use App\DataTransferObjects\Financial\PayablePaymentData;
use App\Enums\CompanyPermission;
use App\Enums\ExpenseCategoryType;
use App\Enums\PaymentMethod;
use App\Enums\StockDocumentType;
use App\Models\Company;
use App\Models\ExpenseCategory;
use App\Models\FinancialAccount;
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
        abort_unless($this->permissions->allows($user, $company, CompanyPermission::CreatePurchases)
            && $this->permissions->allows($user, $company, CompanyPermission::CreatePayables), 403);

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

        return DB::transaction(function () use ($company, $user, $header, $items, $payment, $key, $paid, $split, $now): StockDocument {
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
                $paidAt = $now->setDateFrom($payment['paid_at']);
                $this->payments->record($company, $payable->installments()->sole(), $account, $user, new PayablePaymentData(
                    settledPrincipalAmount: $payable->total_amount,
                    method: PaymentMethod::from($payment['method']),
                    paidAt: $paidAt->utc(),
                ));
            }

            return $purchase;
        }, 3);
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
