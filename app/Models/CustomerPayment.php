<?php

namespace App\Models;

use App\Enums\CustomerPaymentStatus;
use App\Enums\PaymentMethod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerPayment extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'payment_number',
        'sales_invoice_id',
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
        'status' => CustomerPaymentStatus::Posted->value,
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
            'status' => CustomerPaymentStatus::class,
            'voided_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<SalesInvoice, $this>
     */
    public function salesInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class);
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

        return $query->whereHas('salesInvoice.salesOrder', static function (Builder $soQuery) use ($ids): void {
            $soQuery->whereIn($soQuery->qualifyColumn('warehouse_id'), $ids);
        });
    }

    public function isVisibleTo(User $user): bool
    {
        if ($user->hasAllWarehouseAccess()) {
            return true;
        }

        if ($this->relationLoaded('salesInvoice') && $this->salesInvoice?->relationLoaded('salesOrder')) {
            $warehouseId = $this->salesInvoice->salesOrder?->warehouse_id;
        } else {
            $warehouseId = SalesOrder::query()
                ->whereIn('id', SalesInvoice::query()
                    ->select('sales_order_id')
                    ->whereKey($this->sales_invoice_id))
                ->value('warehouse_id');
        }

        return $warehouseId !== null && $user->canAccessWarehouse((int) $warehouseId);
    }
}
