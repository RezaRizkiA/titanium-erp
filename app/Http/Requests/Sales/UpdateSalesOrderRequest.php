<?php

namespace App\Http\Requests\Sales;

use App\Models\SalesOrder;

class UpdateSalesOrderRequest extends StoreSalesOrderRequest
{
    public function authorize(): bool
    {
        if (! parent::authorize()) {
            return false;
        }

        $user = $this->user();
        $so = $this->route('salesOrder');

        if ($user !== null && $so instanceof SalesOrder && ! $user->canAccessWarehouse((int) $so->warehouse_id)) {
            return false;
        }

        return true;
    }
}
