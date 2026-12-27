<?php

namespace App\Http\Requests\Procurement;

use App\Enums\SystemPermission;
use Illuminate\Foundation\Http\FormRequest;

class RejectPurchaseOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->can(SystemPermission::PurchaseOrdersApprove->value);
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
