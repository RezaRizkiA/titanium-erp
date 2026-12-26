<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\SystemRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, LogsActivity, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'position',
        'password',
        'is_active',
        'must_change_password',
        'has_all_warehouse_access',
        'last_login_at',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
        'must_change_password' => false,
        'has_all_warehouse_access' => true,
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'has_all_warehouse_access' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }

    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value): ?string => $value !== null ? mb_strtolower(trim($value)) : null,
        );
    }

    /**
     * @return BelongsToMany<Warehouse, $this>
     */
    public function warehouses(): BelongsToMany
    {
        return $this->belongsToMany(Warehouse::class, 'user_warehouse')->withTimestamps();
    }

    public function hasAllWarehouseAccess(): bool
    {
        return $this->hasRole(SystemRole::SuperAdmin->value) || (bool) $this->has_all_warehouse_access;
    }

    /**
     * @return list<int>|null
     */
    public function accessibleWarehouseIds(): ?array
    {
        if ($this->hasAllWarehouseAccess()) {
            return null;
        }

        if ($this->relationLoaded('warehouses')) {
            return $this->warehouses
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->values()
                ->all();
        }

        return $this->warehouses()
            ->pluck('warehouses.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    public function canAccessWarehouse(Warehouse|int $warehouse): bool
    {
        if ($this->hasAllWarehouseAccess()) {
            return true;
        }

        $targetId = $warehouse instanceof Warehouse ? (int) $warehouse->id : $warehouse;

        return in_array($targetId, $this->accessibleWarehouseIds() ?? [], true);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('User')
            ->logOnly(['name', 'email', 'phone', 'position', 'is_active', 'must_change_password', 'has_all_warehouse_access'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
