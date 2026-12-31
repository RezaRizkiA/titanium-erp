<?php

namespace App\Models;

use App\Enums\SupplierInvoiceStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupplierInvoice extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'invoice_number',
        'supplier_invoice_number',
        'purchase_order_id',
        'supplier_id',
        'invoice_date',
        'due_date',
        'tax_rate',
        'subtotal',
        'tax_amount',
        'grand_total',
        'paid_amount',
        'status',
        'notes',
        'created_by',
        'posted_by',
        'posted_at',
        'cancelled_by',
        'cancelled_at',
        'cancellation_reason',
        'voided_by',
        'voided_at',
        'void_reason',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'paid_amount' => '0.00',
        'status' => SupplierInvoiceStatus::Draft->value,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'invoice_date' => 'date',
            'due_date' => 'date',
            'tax_rate' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'grand_total' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'status' => SupplierInvoiceStatus::class,
            'posted_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsToMany<GoodsReceipt, $this>
     */
    public function goodsReceipts(): BelongsToMany
    {
        return $this->belongsToMany(GoodsReceipt::class, 'supplier_invoice_goods_receipts')
            ->withPivot('is_active_claim')
            ->withTimestamps()
            ->orderBy('goods_receipts.id');
    }

    /**
     * @return HasMany<SupplierInvoiceItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SupplierInvoiceItem::class)->orderBy('id');
    }

    /**
     * @return HasMany<SupplierInvoicePayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(SupplierInvoicePayment::class)->orderBy('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $ids = $user->accessibleWarehouseIds();

        if ($ids === null) {
            return $query;
        }

        if ($ids === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas('purchaseOrder', static function (Builder $poQuery) use ($ids): void {
            $poQuery->whereIn($poQuery->qualifyColumn('warehouse_id'), $ids);
        });
    }

    public function isVisibleTo(User $user): bool
    {
        if ($user->hasAllWarehouseAccess()) {
            return true;
        }

        $warehouseId = $this->relationLoaded('purchaseOrder')
            ? $this->purchaseOrder?->warehouse_id
            : PurchaseOrder::query()->whereKey($this->purchase_order_id)->value('warehouse_id');

        return $warehouseId !== null && $user->canAccessWarehouse((int) $warehouseId);
    }

    protected function balanceDue(): Attribute
    {
        return Attribute::get(
            fn (): string => bcsub((string) $this->grand_total, (string) $this->paid_amount, 2),
        );
    }

    protected function isOverdue(): Attribute
    {
        return Attribute::get(
            fn (): bool => in_array($this->status, [SupplierInvoiceStatus::Unpaid, SupplierInvoiceStatus::PartiallyPaid], true)
                && $this->due_date !== null
                && $this->due_date->toDateString() < now()->toDateString(),
        );
    }
}
