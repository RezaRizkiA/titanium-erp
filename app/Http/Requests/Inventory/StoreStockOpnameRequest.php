<?php

namespace App\Http\Requests\Inventory;

use App\Enums\StockOpnameStatus;
use App\Enums\StockOpnameType;
use App\Enums\SystemPermission;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\Warehouse;
use App\Support\QueryFilter;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreStockOpnameRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->can(SystemPermission::StockOpnamesCreate->value);
    }

    protected function prepareForValidation(): void
    {
        $items = $this->input('items');

        if (is_array($items)) {
            $items = array_map(function (mixed $item): mixed {
                if (! is_array($item)) {
                    return $item;
                }

                $item['product_id'] = $this->normalizeIntegerString($item['product_id'] ?? null);
                $item['counted_qty'] = $this->normalizeIntegerString($item['counted_qty'] ?? null);
                $item['unit_cost'] = $this->normalizeNullableString($item['unit_cost'] ?? null);
                $item['notes'] = $this->normalizeNullableString($item['notes'] ?? null);

                return $item;
            }, $items);
        }

        $type = $this->input('type');
        $countedAt = $this->input('counted_at');

        $this->merge([
            'warehouse_id' => $this->normalizeIntegerString($this->input('warehouse_id')),
            'type' => is_string($type) ? trim($type) : $type,
            'counted_at' => is_string($countedAt) ? trim($countedAt) : $countedAt,
            'notes' => $this->normalizeNullableString($this->input('notes')),
            'items' => $items,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isOpeningStock = $this->input('type') === StockOpnameType::OpeningStock->value;

        $activeWarehouseRule = function (string $attribute, mixed $value, Closure $fail): void {
            $id = QueryFilter::positiveBigint(is_scalar($value) ? (string) $value : '');

            if ($id === null || ! Warehouse::query()->whereKey($id)->where('is_active', true)->exists()) {
                $fail('The selected warehouse must be active.');
            }
        };

        $activeProductRule = function (string $attribute, mixed $value, Closure $fail): void {
            $id = QueryFilter::positiveBigint(is_scalar($value) ? (string) $value : '');

            if ($id === null || ! Product::query()->whereKey($id)->where('is_active', true)->exists()) {
                $fail('The selected product must be active.');
            }
        };

        $strictDateRule = function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches) !== 1) {
                $fail('The counted date must be a valid YYYY-MM-DD date.');

                return;
            }

            $year = (int) $matches[1];
            $month = (int) $matches[2];
            $day = (int) $matches[3];

            if ($year < 1900 || $year > 9999 || ! checkdate($month, $day, $year)) {
                $fail('The counted date must be a valid calendar date between 1900 and 9999.');
            }
        };

        return [
            'warehouse_id' => ['bail', 'required', 'integer', $activeWarehouseRule],
            'type' => ['required', 'string', Rule::enum(StockOpnameType::class)],
            'counted_at' => ['bail', 'required', 'string', $strictDateRule],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['bail', 'required', 'integer', 'distinct', $activeProductRule],
            'items.*.counted_qty' => ['required', 'integer', 'min:'.($isOpeningStock ? 1 : 0), 'max:2147483647'],
            'items.*.unit_cost' => $isOpeningStock
                ? ['bail', 'required', 'numeric', 'min:0', 'max:9999999999999.99', 'regex:/^\d+(?:\.\d{1,2})?$/']
                : ['nullable'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (
                    $validator->errors()->has('warehouse_id')
                    || $validator->errors()->has('type')
                    || $this->input('type') !== StockOpnameType::OpeningStock->value
                ) {
                    return;
                }

                $warehouseId = QueryFilter::positiveBigint(is_scalar($this->input('warehouse_id')) ? (string) $this->input('warehouse_id') : '');
                $user = $this->user();

                if ($warehouseId === null || $user === null || ! $user->canAccessWarehouse($warehouseId)) {
                    return;
                }

                $items = $this->input('items');
                if (! is_array($items) || $items === []) {
                    return;
                }

                $indexedProductIds = [];
                foreach ($items as $index => $item) {
                    if (! is_array($item) || $validator->errors()->has("items.{$index}.product_id")) {
                        continue;
                    }

                    $productId = QueryFilter::positiveBigint(is_scalar($item['product_id'] ?? null) ? (string) $item['product_id'] : '');
                    if ($productId !== null) {
                        $indexedProductIds[$index] = $productId;
                    }
                }

                if ($indexedProductIds === []) {
                    return;
                }

                $productIds = array_values(array_unique(array_values($indexedProductIds)));
                $excludeOpnameId = $this->routeOpnameId();

                $movedProductIds = StockMovement::query()
                    ->where('warehouse_id', $warehouseId)
                    ->whereIn('product_id', $productIds)
                    ->distinct()
                    ->pluck('product_id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->flip();

                $pendingProductIds = StockOpnameItem::query()
                    ->whereIn('product_id', $productIds)
                    ->whereHas('opname', function ($query) use ($warehouseId, $excludeOpnameId): void {
                        $query->where('warehouse_id', $warehouseId)
                            ->where('type', StockOpnameType::OpeningStock->value)
                            ->where('status', StockOpnameStatus::PendingApproval->value);

                        if ($excludeOpnameId !== null) {
                            $query->whereKeyNot($excludeOpnameId);
                        }
                    })
                    ->distinct()
                    ->pluck('product_id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->flip();

                if ($movedProductIds->isEmpty() && $pendingProductIds->isEmpty()) {
                    return;
                }

                $skus = Product::query()
                    ->whereIn('id', $productIds)
                    ->pluck('sku', 'id');

                foreach ($indexedProductIds as $index => $productId) {
                    $sku = $skus->get($productId) ?? "#{$productId}";

                    if ($movedProductIds->has($productId)) {
                        $validator->errors()->add(
                            "items.{$index}.product_id",
                            "SKU {$sku} already has stock movements in this warehouse — use Periodic Count.",
                        );
                    } elseif ($pendingProductIds->has($productId)) {
                        $validator->errors()->add(
                            "items.{$index}.product_id",
                            "SKU {$sku} already has a pending Opening Stock opname in this warehouse.",
                        );
                    }
                }
            },
        ];
    }

    protected function routeOpnameId(): ?int
    {
        $routeParam = $this->route('stockOpname');

        if ($routeParam instanceof StockOpname) {
            return (int) $routeParam->id;
        }

        if (is_scalar($routeParam)) {
            return QueryFilter::positiveBigint((string) $routeParam);
        }

        return null;
    }

    private function normalizeIntegerString(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);

        return $trimmed !== '' && ctype_digit($trimmed) ? (int) $trimmed : $trimmed;
    }

    private function normalizeNullableString(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
