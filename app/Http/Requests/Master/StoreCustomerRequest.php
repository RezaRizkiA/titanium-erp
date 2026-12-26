<?php

namespace App\Http\Requests\Master;

use App\Enums\SystemPermission;
use App\Models\Customer;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->can(SystemPermission::CustomersCreate->value);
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
        $rules = [
            'code' => [
                'required',
                'string',
                'max:30',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value)) {
                        return;
                    }

                    $exists = Customer::query()
                        ->whereRaw('LOWER(code) = ?', [mb_strtolower($value)])
                        ->exists();

                    if ($exists) {
                        $fail('The customer code has already been taken.');
                    }
                },
            ],
            'name' => ['required', 'string', 'max:200'],
            'contact_person' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:1000'],
            'tax_id' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];

        if ($this->user()?->can(SystemPermission::CustomersManageCredit->value)) {
            $rules['payment_terms_days'] = ['sometimes', 'nullable', 'integer', 'min:0', 'max:365'];
            $rules['credit_limit'] = ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999.99'];
        }

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->user()?->can(SystemPermission::CustomersManageCredit->value)) {
                return;
            }

            if ($validator->errors()->has('payment_terms_days') || $validator->errors()->has('credit_limit')) {
                return;
            }

            $terms = (int) ($this->input('payment_terms_days') ?? 0);
            $limit = (float) ($this->input('credit_limit') ?? 0);

            if ($terms > 0 && $limit == 0.0) {
                $validator->errors()->add(
                    'credit_limit',
                    'Credit limit must be greater than 0 when payment terms are greater than 0 days.',
                );
            } elseif ($terms === 0 && $limit > 0.0) {
                $validator->errors()->add(
                    'payment_terms_days',
                    'Payment terms must be greater than 0 days when a credit limit is assigned.',
                );
            }
        });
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
