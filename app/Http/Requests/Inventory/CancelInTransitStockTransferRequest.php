<?php

namespace App\Http\Requests\Inventory;

use App\Enums\SystemPermission;
use Illuminate\Foundation\Http\FormRequest;

class CancelInTransitStockTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->can(SystemPermission::StockTransfersCancelInTransit->value);
    }

    protected function prepareForValidation(): void
    {
        $reason = $this->input('cancellation_reason');

        if (is_string($reason)) {
            $this->merge([
                'cancellation_reason' => trim($reason),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'cancellation_reason' => ['required', 'string', 'max:500'],
        ];
    }
}
