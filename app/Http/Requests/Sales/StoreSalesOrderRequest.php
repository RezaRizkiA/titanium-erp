<?php

namespace App\Http\Requests\Sales;

use App\Enums\SystemPermission;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Warehouse;
use App\Support\QueryFilter;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreSalesOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null || ! $user->can(SystemPermission::SalesOrdersCreate->value)) {
            return false;
        }

        $rawWarehouseId = $this->input('warehouse_id');
        $warehouseId = is_int($rawWarehouseId) || is_string($rawWarehouseId)
            ? QueryFilter::positiveBigint((string) $rawWarehouseId)
            : null;

        if ($warehouseId !== null && ! $user->canAccessWarehouse($warehouseId)) {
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
                $item['ordered_qty'] = $this->normalizeIntegerString($item['ordered_qty'] ?? null);
                $item['unit_price'] = is_string($item['unit_price'] ?? null) ? trim($item['unit_price']) : ($item['unit_price'] ?? null);
                $item['notes'] = $this->normalizeNullableString($item['notes'] ?? null);

                return $item;
            }, $items);
        }

        $taxRate = $this->input('tax_rate');
        $orderDate = $this->input('order_date');

        $this->merge([
            'customer_id' => $this->normalizeIntegerString($this->input('customer_id')),
            'warehouse_id' => $this->normalizeIntegerString($this->input('warehouse_id')),
            'customer_po_number' => $this->normalizeNullableString($this->input('customer_po_number')),
            'order_date' => is_string($orderDate) ? trim($orderDate) : $orderDate,
            'expected_delivery_date' => $this->normalizeNullableString($this->input('expected_delivery_date')),
            'tax_rate' => is_string($taxRate) ? trim($taxRate) : $taxRate,
            'notes' => $this->normalizeNullableString($this->input('notes')),
            'items' => $items,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $activeCustomerRule = function (string $attribute, mixed $value, Closure $fail): void {
            $id = QueryFilter::positiveBigint(is_scalar($value) ? (string) $value : '');

            if ($id === null || ! Customer::query()->whereKey($id)->where('is_active', true)->exists()) {
                $fail('The selected customer must be active.');
            }
        };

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
                $fail('The :attribute must be a valid YYYY-MM-DD date.');

                return;
            }

            $year = (int) $matches[1];
            $month = (int) $matches[2];
            $day = (int) $matches[3];

            if ($year < 1900 || $year > 9999 || ! checkdate($month, $day, $year)) {
                $fail('The :attribute must be a valid calendar date between 1900 and 9999.');
            }
        };

        return [
            'customer_id' => ['bail', 'required', 'integer', $activeCustomerRule],
            'warehouse_id' => ['bail', 'required', 'integer', $activeWarehouseRule],
            'customer_po_number' => ['nullable', 'string', 'max:100'],
            'order_date' => ['bail', 'required', 'string', 'date_format:Y-m-d', $strictDateRule],
            'expected_delivery_date' => ['bail', 'nullable', 'string', 'date_format:Y-m-d', $strictDateRule, 'after_or_equal:order_date'],
            'tax_rate' => ['bail', 'required', 'numeric', 'between:0,100', 'regex:/^\d+(?:\.\d{1,2})?$/'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['bail', 'required', 'integer', 'distinct', $activeProductRule],
            'items.*.ordered_qty' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'items.*.unit_price' => ['bail', 'required', 'numeric', 'gt:0', 'max:9999999999999.99', 'regex:/^\d+(?:\.\d{1,2})?$/'],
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
