<?php

namespace App\Http\Requests\Procurement;

use App\Enums\SystemPermission;
use App\Models\SupplierInvoice;
use Illuminate\Foundation\Http\FormRequest;

class VoidSupplierInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null || ! $user->can(SystemPermission::SupplierInvoicesVoid->value)) {
            return false;
        }

        $invoice = $this->route('supplierInvoice');

        return ! ($invoice instanceof SupplierInvoice) || $invoice->isVisibleTo($user);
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
