<?php

namespace App\Http\Requests\Procurement;

use App\Enums\SystemPermission;
use App\Models\GoodsReceipt;
use Illuminate\Foundation\Http\FormRequest;

class CancelPostedGoodsReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null || ! $user->can(SystemPermission::GoodsReceiptsCancelPosted->value)) {
            return false;
        }

        $goodsReceipt = $this->route('goodsReceipt');

        if ($goodsReceipt instanceof GoodsReceipt && ! $user->canAccessWarehouse((int) $goodsReceipt->warehouse_id)) {
            return false;
        }

        return true;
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
