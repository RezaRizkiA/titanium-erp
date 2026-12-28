<?php

namespace App\Http\Requests\Sales;

use App\Enums\SystemPermission;
use Illuminate\Foundation\Http\FormRequest;

class RejectCreditSalesOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->can(SystemPermission::SalesOrdersApproveCredit->value);
    }

    protected function prepareForValidation(): void
    {
        $reason = $this->input('rejection_reason');

        if (is_string($reason)) {
            $this->merge([
                'rejection_reason' => trim($reason),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'rejection_reason' => ['required', 'string', 'max:500'],
        ];
    }
}
