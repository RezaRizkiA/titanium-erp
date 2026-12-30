<?php

namespace App\Http\Requests\Sales;

use App\Enums\SystemPermission;
use App\Models\DeliveryOrder;
use App\Models\SalesOrder;
use App\Support\QueryFilter;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreSalesInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null || ! $user->can(SystemPermission::SalesInvoicesCreate->value)) {
            return false;
        }

        $rawSoId = $this->input('sales_order_id');
        $soId = is_int($rawSoId)
            ? ($rawSoId > 0 ? $rawSoId : null)
            : (is_string($rawSoId) ? QueryFilter::positiveBigint($rawSoId) : null);

        if ($soId !== null && ! $user->hasAllWarehouseAccess()) {
            $warehouseId = SalesOrder::query()
                ->whereKey($soId)
                ->value('warehouse_id');

            if ($warehouseId !== null && ! $user->canAccessWarehouse((int) $warehouseId)) {
                return false;
            }
        }

        if (! $user->hasAllWarehouseAccess()) {
            $doIds = $this->normalizePositiveIds($this->input('delivery_order_ids'));

            if ($doIds !== []) {
                $accessibleIds = $user->accessibleWarehouseIds() ?? [];
                $hasOutOfScopeDo = DeliveryOrder::query()
                    ->whereIn('id', $doIds)
                    ->when(
                        $accessibleIds !== [],
                        static fn ($query) => $query->whereNotIn('warehouse_id', $accessibleIds),
                    )
                    ->exists();

                if ($hasOutOfScopeDo) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @return list<int>
     */
    private function normalizePositiveIds(mixed $rawIds): array
    {
        if (! is_array($rawIds)) {
            return [];
        }

        $ids = [];
        foreach ($rawIds as $rawId) {
            $id = is_int($rawId)
                ? ($rawId > 0 ? $rawId : null)
                : (is_string($rawId) ? QueryFilter::positiveBigint($rawId) : null);

            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    protected function prepareForValidation(): void
    {
        $rawDoIds = $this->input('delivery_order_ids');
        $normalizedDoIds = is_array($rawDoIds)
            ? array_values(array_map($this->normalizeIntegerString(...), $rawDoIds))
            : $rawDoIds;

        $invoiceDate = $this->input('invoice_date');
        $dueDate = $this->input('due_date');

        $this->replace([
            'sales_order_id' => $this->normalizeIntegerString($this->input('sales_order_id')),
            'invoice_date' => is_string($invoiceDate) ? trim($invoiceDate) : $invoiceDate,
            'due_date' => $this->normalizeNullableString($dueDate),
            'delivery_order_ids' => $normalizedDoIds,
            'notes' => $this->normalizeNullableString($this->input('notes')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $strictDateRule = $this->strictDateRule();

        return [
            'sales_order_id' => ['bail', 'required', 'integer', 'exists:sales_orders,id'],
            'invoice_date' => ['bail', 'required', 'string', 'date_format:Y-m-d', $strictDateRule],
            'due_date' => ['bail', 'nullable', 'string', 'date_format:Y-m-d', $strictDateRule, 'after_or_equal:invoice_date'],
            'delivery_order_ids' => ['required', 'array', 'min:1'],
            'delivery_order_ids.*' => ['bail', 'required', 'integer', 'distinct', 'exists:delivery_orders,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    private function strictDateRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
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
