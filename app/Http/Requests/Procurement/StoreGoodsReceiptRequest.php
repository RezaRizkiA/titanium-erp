<?php

namespace App\Http\Requests\Procurement;

use App\Enums\SystemPermission;
use App\Models\PurchaseOrder;
use App\Support\QueryFilter;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreGoodsReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null || ! $user->can(SystemPermission::GoodsReceiptsCreate->value)) {
            return false;
        }

        $rawPoId = $this->input('purchase_order_id');
        $poId = is_int($rawPoId) || is_string($rawPoId)
            ? QueryFilter::positiveBigint((string) $rawPoId)
            : null;

        if ($poId !== null) {
            $po = PurchaseOrder::query()->select(['id', 'warehouse_id'])->find($poId);

            if ($po !== null && ! $user->canAccessWarehouse((int) $po->warehouse_id)) {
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

                $item['purchase_order_item_id'] = $this->normalizeIntegerString($item['purchase_order_item_id'] ?? null);
                $item['quantity'] = $this->normalizeIntegerString($item['quantity'] ?? null);
                $item['notes'] = $this->normalizeNullableString($item['notes'] ?? null);
                unset($item['unit_cost']);

                return $item;
            }, $items);
        }

        $receivedDate = $this->input('received_date');

        $this->merge([
            'purchase_order_id' => $this->normalizeIntegerString($this->input('purchase_order_id')),
            'received_date' => is_string($receivedDate) ? trim($receivedDate) : $receivedDate,
            'supplier_delivery_note' => $this->normalizeNullableString($this->input('supplier_delivery_note')),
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
            'purchase_order_id' => ['bail', 'required', 'integer', 'exists:purchase_orders,id'],
            'received_date' => ['bail', 'required', 'string', 'date_format:Y-m-d', $strictDateRule],
            'supplier_delivery_note' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.purchase_order_item_id' => ['bail', 'required', 'integer', 'distinct', 'exists:purchase_order_items,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    protected function normalizeIntegerString(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);

        return $trimmed !== '' && ctype_digit($trimmed) ? (int) $trimmed : $trimmed;
    }

    protected function normalizeNullableString(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
