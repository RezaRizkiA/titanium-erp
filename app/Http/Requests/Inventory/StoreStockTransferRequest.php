<?php

namespace App\Http\Requests\Inventory;

use App\Enums\SystemPermission;
use App\Models\Product;
use App\Models\Warehouse;
use App\Support\QueryFilter;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreStockTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null || ! $user->can(SystemPermission::StockTransfersCreate->value)) {
            return false;
        }

        $rawWarehouseId = $this->input('source_warehouse_id');
        $sourceWarehouseId = is_int($rawWarehouseId) || is_string($rawWarehouseId)
            ? QueryFilter::positiveBigint((string) $rawWarehouseId)
            : null;

        if ($sourceWarehouseId !== null && ! $user->canAccessWarehouse($sourceWarehouseId)) {
            return false;
        }

        return true;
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
                $item['quantity'] = $this->normalizeIntegerString($item['quantity'] ?? null);
                $item['notes'] = $this->normalizeNullableString($item['notes'] ?? null);

                return $item;
            }, $items);
        }

        $this->merge([
            'source_warehouse_id' => $this->normalizeIntegerString($this->input('source_warehouse_id')),
            'destination_warehouse_id' => $this->normalizeIntegerString($this->input('destination_warehouse_id')),
            'notes' => $this->normalizeNullableString($this->input('notes')),
            'items' => $items,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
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

        return [
            'source_warehouse_id' => ['bail', 'required', 'integer', $activeWarehouseRule],
            'destination_warehouse_id' => [
                'bail',
                'required',
                'integer',
                'different:source_warehouse_id',
                $activeWarehouseRule,
            ],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['bail', 'required', 'integer', 'distinct', $activeProductRule],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ];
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
