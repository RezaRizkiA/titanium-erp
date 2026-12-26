<?php

namespace App\Http\Requests\Master;

use App\Enums\SystemPermission;
use App\Models\Customer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateCustomerCreditTermsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $customer = $this->route('customer');

        return $user !== null
            && $customer instanceof Customer
            && $user->can(SystemPermission::CustomersManageCredit->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'payment_terms_days' => ['required', 'integer', 'min:0', 'max:365'],
            'credit_limit' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999.99'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->has('payment_terms_days') || $validator->errors()->has('credit_limit')) {
                return;
            }

            $terms = (int) $this->input('payment_terms_days');
            $limit = (float) $this->input('credit_limit');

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
}
