<?php

namespace App\Http\Requests\Inventory;

use App\Models\StockTransfer;

class UpdateStockTransferRequest extends StoreStockTransferRequest
{
    public function authorize(): bool
    {
        if (! parent::authorize()) {
            return false;
        }

        $routeParam = $this->route('transfer');
        $user = $this->user();

        if ($routeParam instanceof StockTransfer && $user !== null && ! $user->canAccessWarehouse((int) $routeParam->source_warehouse_id)) {
            return false;
        }

        return true;
    }
}
