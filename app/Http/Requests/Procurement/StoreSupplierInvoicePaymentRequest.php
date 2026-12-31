<?php

namespace App\Http\Requests\Procurement;

use App\Enums\PaymentMethod;
use App\Enums\SystemPermission;
use App\Models\SupplierInvoice;
use DateTimeImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSupplierInvoicePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null || ! $user->can(SystemPermission::SupplierPaymentsCreate->value)) {
            return false;
        }

        $invoice = $this->route('supplierInvoice');

        return ! ($invoice instanceof SupplierInvoice) || $invoice->isVisibleTo($user);
    }

    protected function prepareForValidation(): void
    {
        $updates = [];

        foreach (['payment_date', 'amount', 'payment_method', 'reference_number', 'notes'] as $field) {
            $value = $this->input($field);
            if (is_string($value)) {
                $updates[$field] = trim($value);
            }
        }

        if ($updates !== []) {
            $this->merge($updates);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'payment_date' => [
                'required',
                'string',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! is_string($value)) {
                        $fail('The payment date must be a valid date (YYYY-MM-DD).');

                        return;
                    }

                    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
                    $year = $parsed !== false ? (int) $parsed->format('Y') : 0;

                    if ($parsed === false || $parsed->format('Y-m-d') !== $value || $year < 1900 || $year > 9999) {
                        $fail('The payment date must be a valid date (YYYY-MM-DD).');
                    }
                },
            ],
            'amount' => [
                'required',
                'numeric',
                'gt:0',
                'regex:/^\d{1,13}(\.\d{1,2})?$/',
            ],
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'amount.regex' => 'The amount may have at most 2 decimal places and up to 13 integer digits.',
        ];
    }
}
