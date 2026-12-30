<?php

namespace App\Http\Requests\Procurement;

use App\Enums\SystemPermission;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Support\QueryFilter;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreSupplierInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null || ! $user->can(SystemPermission::SupplierInvoicesCreate->value)) {
            return false;
        }

        $rawPoId = $this->input('purchase_order_id');
        $poId = is_int($rawPoId)
            ? ($rawPoId > 0 ? $rawPoId : null)
            : (is_string($rawPoId) ? QueryFilter::positiveBigint($rawPoId) : null);

        if ($poId !== null && ! $user->hasAllWarehouseAccess()) {
            $warehouseId = PurchaseOrder::query()
                ->whereKey($poId)
                ->value('warehouse_id');

            if ($warehouseId !== null && ! $user->canAccessWarehouse((int) $warehouseId)) {
                return false;
            }
        }

        if (! $user->hasAllWarehouseAccess()) {
            $grIds = $this->normalizePositiveIds($this->input('goods_receipt_ids'));

            if ($grIds !== []) {
                $accessibleIds = $user->accessibleWarehouseIds() ?? [];
                $hasOutOfScopeGr = GoodsReceipt::query()
                    ->whereIn('id', $grIds)
                    ->when(
                        $accessibleIds !== [],
                        static fn ($query) => $query->whereNotIn('warehouse_id', $accessibleIds),
                    )
                    ->exists();

                if ($hasOutOfScopeGr) {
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
        $rawGrIds = $this->input('goods_receipt_ids');
        $normalizedGrIds = is_array($rawGrIds)
            ? array_values(array_map($this->normalizeIntegerString(...), $rawGrIds))
            : $rawGrIds;

        $invoiceDate = $this->input('invoice_date');
        $dueDate = $this->input('due_date');

        $payload = [
            'purchase_order_id' => $this->normalizeIntegerString($this->input('purchase_order_id')),
            'supplier_invoice_number' => $this->normalizeTrimmedString($this->input('supplier_invoice_number')),
            'invoice_date' => is_string($invoiceDate) ? trim($invoiceDate) : $invoiceDate,
            'due_date' => $this->normalizeNullableString($dueDate),
            'goods_receipt_ids' => $normalizedGrIds,
            'notes' => $this->normalizeNullableString($this->input('notes')),
        ];

        $this->replace($payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $strictDateRule = $this->strictDateRule();

        return [
            'purchase_order_id' => ['bail', 'required', 'integer', 'exists:purchase_orders,id'],
            'supplier_invoice_number' => ['required', 'string', 'max:100'],
            'invoice_date' => ['bail', 'required', 'string', 'date_format:Y-m-d', $strictDateRule],
            'due_date' => ['bail', 'nullable', 'string', 'date_format:Y-m-d', $strictDateRule, 'after_or_equal:invoice_date'],
            'goods_receipt_ids' => ['required', 'array', 'min:1'],
            'goods_receipt_ids.*' => ['bail', 'required', 'integer', 'distinct', 'exists:goods_receipts,id'],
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

    private function normalizeTrimmedString(mixed $value): mixed
    {
        return is_string($value) ? trim($value) : $value;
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
