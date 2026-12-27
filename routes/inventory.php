<?php

use App\Enums\SystemPermission;
use App\Http\Controllers\Inventory\InventoryStockController;
use Illuminate\Support\Facades\Route;

Route::get('/stocks', [InventoryStockController::class, 'index'])
    ->middleware('permission:'.SystemPermission::InventoryStocksView->value)
    ->name('stocks.index');
