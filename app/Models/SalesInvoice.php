<?php

namespace App\Models;

use App\Enums\SalesInvoiceStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesInvoice extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'invoice_number',
        'sales_order_id',
        'customer_id',
        'invoice_date',
        'due_date',
        'tax_rate',
        'subtotal',
        'tax_amount',
        'grand_total',
        'total_cogs',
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
        'total_cogs' => '0.00',
        'paid_amount' => '0.00',
        'status' => SalesInvoiceStatus::Draft->value,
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
            'total_cogs' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'status' => SalesInvoiceStatus::class,
            'posted_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<SalesOrder, $this>
     */
    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsToMany<DeliveryOrder, $this>
     */
    public function deliveryOrders(): BelongsToMany
    {
        return $this->belongsToMany(DeliveryOrder::class, 'sales_invoice_delivery_orders')
            ->withPivot('is_active_claim')
            ->withTimestamps()
            ->orderBy('delivery_orders.id');
    }

    /**
     * @return HasMany<SalesInvoiceItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SalesInvoiceItem::class)->orderBy('id');
    }

    /**
     * @return HasMany<CustomerPayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(CustomerPayment::class)->orderBy('id');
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

        return $query->whereHas('salesOrder', static function (Builder $soQuery) use ($ids): void {
            $soQuery->whereIn($soQuery->qualifyColumn('warehouse_id'), $ids);
        });
    }

    public function isVisibleTo(User $user): bool
    {
        if ($user->hasAllWarehouseAccess()) {
            return true;
        }

        $warehouseId = $this->relationLoaded('salesOrder')
            ? $this->salesOrder?->warehouse_id
            : SalesOrder::query()->whereKey($this->sales_order_id)->value('warehouse_id');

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
            fn (): bool => in_array($this->status, [SalesInvoiceStatus::Unpaid, SalesInvoiceStatus::PartiallyPaid], true)
                && $this->due_date !== null
                && $this->due_date->toDateString() < now()->toDateString(),
        );
    }
}
