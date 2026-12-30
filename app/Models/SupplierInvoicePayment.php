<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\SupplierPaymentStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierInvoicePayment extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'payment_number',
        'supplier_invoice_id',
        'payment_date',
        'amount',
        'payment_method',
        'reference_number',
        'notes',
        'status',
        'created_by',
        'voided_by',
        'voided_at',
        'void_reason',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => SupplierPaymentStatus::Posted->value,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payment_date' => 'date',
            'amount' => 'decimal:2',
            'payment_method' => PaymentMethod::class,
            'status' => SupplierPaymentStatus::class,
            'voided_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<SupplierInvoice, $this>
     */
    public function supplierInvoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class);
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

        return $query->whereHas('supplierInvoice.purchaseOrder', static function (Builder $poQuery) use ($ids): void {
            $poQuery->whereIn($poQuery->qualifyColumn('warehouse_id'), $ids);
        });
    }

    public function isVisibleTo(User $user): bool
    {
        if ($user->hasAllWarehouseAccess()) {
            return true;
        }

        if ($this->relationLoaded('supplierInvoice') && $this->supplierInvoice?->relationLoaded('purchaseOrder')) {
            $warehouseId = $this->supplierInvoice->purchaseOrder?->warehouse_id;
        } else {
            $warehouseId = PurchaseOrder::query()
                ->whereIn('id', SupplierInvoice::query()
                    ->select('purchase_order_id')
                    ->whereKey($this->supplier_invoice_id))
                ->value('warehouse_id');
        }

        return $warehouseId !== null && $user->canAccessWarehouse((int) $warehouseId);
    }
}
