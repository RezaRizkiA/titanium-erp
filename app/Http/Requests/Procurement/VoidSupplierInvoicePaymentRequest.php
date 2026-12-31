<?php

namespace App\Http\Requests\Procurement;

use App\Enums\SystemPermission;
use App\Models\SupplierInvoicePayment;
use Illuminate\Foundation\Http\FormRequest;

class VoidSupplierInvoicePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null || ! $user->can(SystemPermission::SupplierPaymentsVoid->value)) {
            return false;
        }

        $payment = $this->route('supplierPayment');

        return ! ($payment instanceof SupplierInvoicePayment) || $payment->isVisibleTo($user);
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
