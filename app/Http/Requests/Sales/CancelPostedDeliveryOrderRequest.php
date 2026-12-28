<?php

namespace App\Http\Requests\Sales;

use App\Enums\SystemPermission;
use App\Models\DeliveryOrder;
use Illuminate\Foundation\Http\FormRequest;

class CancelPostedDeliveryOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null || ! $user->can(SystemPermission::DeliveryOrdersCancelPosted->value)) {
            return false;
        }

        $deliveryOrder = $this->route('deliveryOrder');

        if ($deliveryOrder instanceof DeliveryOrder && ! $user->canAccessWarehouse((int) $deliveryOrder->warehouse_id)) {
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
