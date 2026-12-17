<?php

namespace App\Models;

use App\Enums\SaleOrigin;
use App\Enums\SaleStatus;
use Database\Factories\SaleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'client_id',
    'cash_session_id',
    'status',
    'origin',
    'reference_key',
    'gross_amount',
    'discount_amount',
    'final_amount',
    'paid_amount',
    'outstanding_amount',
    'notes',
    'sold_by',
    'sold_at',
    'cancelled_by',
    'cancelled_at',
    'cancellation_reason',
])]
class Sale extends Model
{
    /** @use HasFactory<SaleFactory> */
    use HasFactory;

    protected $guarded = ['company_id'];

    /** Vendas diretas. O fechamento de atendimento já entra pelo próprio atendimento. */
    public function scopeDirectSalesBetween(Builder $query, Company $company, \DateTimeInterface $start, \DateTimeInterface $end): Builder
    {
        return $query->where('company_id', $company->id)
            ->whereIn('status', [SaleStatus::Completed, SaleStatus::Partial, SaleStatus::Paid])
            ->where('origin', '!=', SaleOrigin::AttendanceCheckout)
            ->whereBetween('sold_at', [$start, $end]);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SaleStatus::class,
            'origin' => SaleOrigin::class,
            'gross_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'final_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'outstanding_amount' => 'decimal:2',
            'sold_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * @return BelongsTo<CashSession, $this>
     */
    public function cashSession(): BelongsTo
    {
        return $this->belongsTo(CashSession::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sold_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * @return HasMany<SaleItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    /** @return HasMany<SaleFiscalDocument, $this> */
    public function fiscalDocuments(): HasMany
    {
        return $this->hasMany(SaleFiscalDocument::class);
    }

    /**
     * @return HasOne<Receivable, $this>
     */
    public function receivable(): HasOne
    {
        return $this->hasOne(Receivable::class);
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * @return HasOne<StockDocument, $this>
     */
    public function stockDocument(): HasOne
    {
        return $this->hasOne(StockDocument::class);
    }

    /**
     * @return HasOne<Order, $this>
     */
    public function order(): HasOne
    {
        return $this->hasOne(Order::class);
    }
}
