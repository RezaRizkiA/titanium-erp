<?php

namespace App\Http\Requests\Inventory;

use App\Models\StockOpname;

class UpdateStockOpnameRequest extends StoreStockOpnameRequest
{
    public function authorize(): bool
    {
        if (! parent::authorize()) {
            return false;
        }

        $routeParam = $this->route('stockOpname');
        $user = $this->user();

        if ($routeParam instanceof StockOpname && $user !== null && ! $user->canAccessWarehouse((int) $routeParam->warehouse_id)) {
            return false;
        }

        return true;
    }
}
