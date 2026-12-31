<?php

use App\Enums\SystemPermission;
use App\Http\Controllers\Inventory\InventoryStockController;
use App\Http\Controllers\Inventory\StockMovementController;
use App\Http\Controllers\Inventory\StockOpnameController;
use App\Http\Controllers\Inventory\StockTransferController;
use Illuminate\Support\Facades\Route;

Route::get('/stocks', [InventoryStockController::class, 'index'])
    ->middleware('permission:'.SystemPermission::InventoryStocksView->value)
    ->name('stocks.index');

Route::get('/stock-movements', [StockMovementController::class, 'index'])
    ->middleware('permission:'.SystemPermission::StockMovementsView->value)
    ->name('stock-movements.index');

Route::get('/transfers', [StockTransferController::class, 'index'])
    ->middleware('permission:'.SystemPermission::StockTransfersView->value)
    ->name('transfers.index');

Route::get('/transfers/create', [StockTransferController::class, 'create'])
    ->middleware('permission:'.SystemPermission::StockTransfersCreate->value)
    ->name('transfers.create');

Route::post('/transfers', [StockTransferController::class, 'store'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::StockTransfersCreate->value, 'idempotent'])
    ->name('transfers.store');

Route::get('/transfers/{transfer}', [StockTransferController::class, 'show'])
    ->middleware('permission:'.SystemPermission::StockTransfersView->value)
    ->name('transfers.show');

Route::get('/transfers/{transfer}/edit', [StockTransferController::class, 'edit'])
    ->middleware('permission:'.SystemPermission::StockTransfersCreate->value)
    ->name('transfers.edit');

Route::put('/transfers/{transfer}', [StockTransferController::class, 'update'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::StockTransfersCreate->value])
    ->name('transfers.update');

Route::post('/transfers/{transfer}/cancel', [StockTransferController::class, 'cancel'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::StockTransfersCreate->value])
    ->name('transfers.cancel');

Route::post('/transfers/{transfer}/ship', [StockTransferController::class, 'ship'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::StockTransfersShip->value])
    ->name('transfers.ship');

Route::post('/transfers/{transfer}/receive', [StockTransferController::class, 'receive'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::StockTransfersReceive->value])
    ->name('transfers.receive');

Route::post('/transfers/{transfer}/cancel-in-transit', [StockTransferController::class, 'cancelInTransit'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::StockTransfersCancelInTransit->value])
    ->name('transfers.cancel-in-transit');

Route::get('/stock-opnames', [StockOpnameController::class, 'index'])
    ->middleware('permission:'.SystemPermission::StockOpnamesView->value)
    ->name('stock-opnames.index');

Route::get('/stock-opnames/create', [StockOpnameController::class, 'create'])
    ->middleware('permission:'.SystemPermission::StockOpnamesCreate->value)
    ->name('stock-opnames.create');

Route::post('/stock-opnames', [StockOpnameController::class, 'store'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::StockOpnamesCreate->value, 'idempotent'])
    ->name('stock-opnames.store');

Route::get('/stock-opnames/{stockOpname}', [StockOpnameController::class, 'show'])
    ->middleware('permission:'.SystemPermission::StockOpnamesView->value)
    ->name('stock-opnames.show');

Route::get('/stock-opnames/{stockOpname}/edit', [StockOpnameController::class, 'edit'])
    ->middleware('permission:'.SystemPermission::StockOpnamesCreate->value)
    ->name('stock-opnames.edit');

Route::put('/stock-opnames/{stockOpname}', [StockOpnameController::class, 'update'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::StockOpnamesCreate->value])
    ->name('stock-opnames.update');

Route::post('/stock-opnames/{stockOpname}/cancel', [StockOpnameController::class, 'cancel'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::StockOpnamesCreate->value])
    ->name('stock-opnames.cancel');

Route::post('/stock-opnames/{stockOpname}/submit', [StockOpnameController::class, 'submit'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::StockOpnamesCreate->value])
    ->name('stock-opnames.submit');

Route::post('/stock-opnames/{stockOpname}/approve', [StockOpnameController::class, 'approve'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::StockOpnamesApprove->value])
    ->name('stock-opnames.approve');

Route::post('/stock-opnames/{stockOpname}/reject', [StockOpnameController::class, 'reject'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::StockOpnamesApprove->value])
    ->name('stock-opnames.reject');
