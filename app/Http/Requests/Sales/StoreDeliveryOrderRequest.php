<?php

namespace App\Http\Requests\Sales;

use App\Enums\SystemPermission;
use App\Models\SalesOrder;
use App\Support\QueryFilter;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreDeliveryOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null || ! $user->can(SystemPermission::DeliveryOrdersCreate->value)) {
            return false;
        }

        $rawSoId = $this->input('sales_order_id');
        $soId = is_int($rawSoId) || is_string($rawSoId)
            ? QueryFilter::positiveBigint((string) $rawSoId)
            : null;

        if ($soId !== null) {
            $so = SalesOrder::query()->select(['id', 'warehouse_id'])->find($soId);

            if ($so !== null && ! $user->canAccessWarehouse((int) $so->warehouse_id)) {
                return false;
            }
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

                $item['sales_order_item_id'] = $this->normalizeIntegerString($item['sales_order_item_id'] ?? null);
                $item['quantity'] = $this->normalizeIntegerString($item['quantity'] ?? null);
                $item['notes'] = $this->normalizeNullableString($item['notes'] ?? null);
                unset($item['unit_cost']);

                return $item;
            }, $items);
        }

        $deliveryDate = $this->input('delivery_date');

        $this->merge([
            'sales_order_id' => $this->normalizeIntegerString($this->input('sales_order_id')),
            'delivery_date' => is_string($deliveryDate) ? trim($deliveryDate) : $deliveryDate,
            'recipient_name' => $this->normalizeNullableString($this->input('recipient_name')),
            'shipping_address' => $this->normalizeNullableString($this->input('shipping_address')),
            'vehicle_number' => $this->normalizeNullableString($this->input('vehicle_number')),
            'notes' => $this->normalizeNullableString($this->input('notes')),
            'items' => $items,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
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
            'sales_order_id' => ['bail', 'required', 'integer', 'exists:sales_orders,id'],
            'delivery_date' => ['bail', 'required', 'string', 'date_format:Y-m-d', $strictDateRule],
            'recipient_name' => ['nullable', 'string', 'max:150'],
            'shipping_address' => ['nullable', 'string', 'max:1000'],
            'vehicle_number' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.sales_order_item_id' => ['bail', 'required', 'integer', 'distinct', 'exists:sales_order_items,id'],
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
