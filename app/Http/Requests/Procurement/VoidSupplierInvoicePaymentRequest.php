<?php

namespace App\Http\Requests\Procurement;

use App\Enums\SystemPermission;
use Illuminate\Foundation\Http\FormRequest;

class VoidSupplierInvoicePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->can(SystemPermission::SupplierPaymentsVoid->value);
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
