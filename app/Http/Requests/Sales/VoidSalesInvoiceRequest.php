<?php

namespace App\Http\Requests\Sales;

use App\Enums\SystemPermission;
use App\Models\SalesInvoice;
use Illuminate\Foundation\Http\FormRequest;

class VoidSalesInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null || ! $user->can(SystemPermission::SalesInvoicesVoid->value)) {
            return false;
        }

        $invoice = $this->route('salesInvoice');

        return ! ($invoice instanceof SalesInvoice) || $invoice->isVisibleTo($user);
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
