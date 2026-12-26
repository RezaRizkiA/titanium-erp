<?php

use App\Http\Controllers\Master\WarehouseController;
use Illuminate\Support\Facades\Route;

Route::get('/warehouses', [WarehouseController::class, 'index'])
    ->middleware('permission:warehouses.view')
    ->name('warehouses.index');

Route::post('/warehouses', [WarehouseController::class, 'store'])
    ->middleware('permission:warehouses.create')
    ->name('warehouses.store');

Route::put('/warehouses/{warehouse}', [WarehouseController::class, 'update'])
    ->middleware('permission:warehouses.update')
    ->name('warehouses.update');

Route::patch('/warehouses/{warehouse}/toggle-status', [WarehouseController::class, 'toggleStatus'])
    ->middleware('permission:warehouses.update')
    ->name('warehouses.toggle-status');
