<?php

namespace App\Http\Requests\Master;

use App\Enums\SystemPermission;
use App\Models\Customer;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class UpdateCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $customer = $this->route('customer');

        return $user !== null
            && $customer instanceof Customer
            && $user->can(SystemPermission::CustomersUpdate->value);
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
        /** @var Customer $customer */
        $customer = $this->route('customer');

        return [
            'code' => [
                'required',
                'string',
                'max:30',
                function (string $attribute, mixed $value, Closure $fail) use ($customer): void {
                    if (! is_string($value)) {
                        return;
                    }

                    $exists = Customer::query()
                        ->whereRaw('LOWER(code) = ?', [mb_strtolower($value)])
                        ->whereKeyNot($customer->id)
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
