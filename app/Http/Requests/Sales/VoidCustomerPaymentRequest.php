<?php

namespace App\Http\Requests\Sales;

use App\Enums\SystemPermission;
use App\Models\CustomerPayment;
use Illuminate\Foundation\Http\FormRequest;

class VoidCustomerPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null || ! $user->can(SystemPermission::CustomerPaymentsVoid->value)) {
            return false;
        }

        $payment = $this->route('customerPayment');

        return ! ($payment instanceof CustomerPayment) || $payment->isVisibleTo($user);
    }

    protected function prepareForValidation(): void
    {
        $reason = $this->input('void_reason');

        if (is_string($reason)) {
            $this->merge([
                'void_reason' => trim($reason),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'void_reason' => ['required', 'string', 'max:500'],
        ];
    }
}
