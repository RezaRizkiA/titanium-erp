<?php

use App\Enums\SystemPermission;
use App\Http\Controllers\Inventory\InventoryStockController;
use App\Http\Controllers\Inventory\StockMovementController;
use Illuminate\Support\Facades\Route;

Route::get('/stocks', [InventoryStockController::class, 'index'])
    ->middleware('permission:'.SystemPermission::InventoryStocksView->value)
    ->name('stocks.index');

Route::get('/stock-movements', [StockMovementController::class, 'index'])
    ->middleware('permission:'.SystemPermission::StockMovementsView->value)
    ->name('stock-movements.index');
