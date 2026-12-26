<?php

namespace App\Http\Requests\Master;

use App\Enums\SystemPermission;
use App\Models\Supplier;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class UpdateSupplierRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $supplier = $this->route('supplier');

        return $user !== null
            && $supplier instanceof Supplier
            && $user->can(SystemPermission::SuppliersUpdate->value);
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'code' => is_string($this->code) ? mb_strtoupper(trim($this->code)) : $this->code,
            'name' => is_string($this->name) ? trim($this->name) : $this->name,
            'contact_person' => $this->normalizeNullableString($this->contact_person),
            'email' => $this->normalizeNullableEmail($this->email),
            'phone' => $this->normalizeNullableString($this->phone),
            'address' => $this->normalizeNullableString($this->address),
            'tax_id' => $this->normalizeNullableString($this->tax_id),
            'notes' => $this->normalizeNullableString($this->notes),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Supplier $supplier */
        $supplier = $this->route('supplier');

        return [
            'code' => [
                'required',
                'string',
                'max:30',
                function (string $attribute, mixed $value, Closure $fail) use ($supplier): void {
                    if (! is_string($value)) {
                        return;
                    }

                    $exists = Supplier::query()
                        ->whereRaw('LOWER(code) = ?', [mb_strtolower($value)])
                        ->whereKeyNot($supplier->id)
                        ->exists();

                    if ($exists) {
                        $fail('The supplier code has already been taken.');
                    }
                },
            ],
            'name' => ['required', 'string', 'max:200'],
            'contact_person' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:1000'],
            'tax_id' => ['nullable', 'string', 'max:50'],
            'payment_terms_days' => ['required', 'integer', 'min:0', 'max:365'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    private function normalizeNullableString(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function normalizeNullableEmail(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $trimmed = mb_strtolower(trim($value));

        return $trimmed === '' ? null : $trimmed;
    }
}
