<?php

namespace App\Http\Requests\Procurement;

use App\Models\PurchaseOrder;

class UpdatePurchaseOrderRequest extends StorePurchaseOrderRequest
{
    public function authorize(): bool
    {
        if (! parent::authorize()) {
            return false;
        }

        $user = $this->user();
        $po = $this->route('purchaseOrder');

        if ($user !== null && $po instanceof PurchaseOrder && ! $user->canAccessWarehouse((int) $po->warehouse_id)) {
            return false;
        }

        return true;
    }
}
