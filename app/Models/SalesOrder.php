<?php

namespace App\Models;

use App\Enums\SalesOrderStatus;
use App\Enums\SystemPermission;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesOrder extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'so_number',
        'customer_id',
        'warehouse_id',
        'customer_po_number',
        'order_date',
        'expected_delivery_date',
        'payment_terms_days',
        'tax_rate',
        'subtotal',
        'tax_amount',
        'grand_total',
        'status',
        'credit_check_triggers',
        'credit_limit_snapshot',
        'credit_exposure_snapshot',
        'notes',
        'created_by',
        'submitted_by',
        'submitted_at',
        'confirmed_by',
        'confirmed_at',
        'credit_approved_by',
        'credit_approved_at',
        'credit_override_reason',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'closed_by',
        'closed_at',
        'close_reason',
        'cancelled_by',
        'cancelled_at',
        'cancellation_reason',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'payment_terms_days' => 0,
        'tax_rate' => '11.00',
        'subtotal' => '0.00',
        'tax_amount' => '0.00',
        'grand_total' => '0.00',
        'status' => SalesOrderStatus::Draft->value,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'order_date' => 'date',
            'expected_delivery_date' => 'date',
            'payment_terms_days' => 'integer',
            'tax_rate' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'grand_total' => 'decimal:2',
            'status' => SalesOrderStatus::class,
            'credit_check_triggers' => 'array',
            'credit_limit_snapshot' => 'decimal:2',
            'credit_exposure_snapshot' => 'decimal:2',
            'submitted_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'credit_approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return HasMany<SalesOrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SalesOrderItem::class)->orderBy('id');
    }

    /**
     * @return HasMany<DeliveryOrder, $this>
     */
    public function deliveryOrders(): HasMany
    {
        return $this->hasMany(DeliveryOrder::class);
    }

    /**
     * @return HasMany<SalesInvoice, $this>
     */
    public function salesInvoices(): HasMany
    {
        return $this->hasMany(SalesInvoice::class);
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
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creditApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'credit_approved_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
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

        $query->whereIn($this->qualifyColumn('warehouse_id'), $ids);

        if (
            ! $user->can(SystemPermission::SalesOrdersCreate->value)
            && ! $user->can(SystemPermission::SalesOrdersApproveCredit->value)
        ) {
            $query->whereIn($this->qualifyColumn('status'), SalesOrderStatus::warehouseVisibleValues());
        }

        return $query;
    }

    public function isVisibleTo(User $user): bool
    {
        if ($user->accessibleWarehouseIds() === null) {
            return true;
        }

        if (! $user->canAccessWarehouse((int) $this->warehouse_id)) {
            return false;
        }

        if (
            ! $user->can(SystemPermission::SalesOrdersCreate->value)
            && ! $user->can(SystemPermission::SalesOrdersApproveCredit->value)
        ) {
            return in_array($this->status->value, SalesOrderStatus::warehouseVisibleValues(), true);
        }

        return true;
    }
}
