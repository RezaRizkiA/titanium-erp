<?php

use App\Enums\SystemPermission;
use App\Http\Controllers\Sales\SalesOrderController;
use Illuminate\Support\Facades\Route;

Route::get('/sales-orders', [SalesOrderController::class, 'index'])
    ->middleware('permission:'.SystemPermission::SalesOrdersView->value)
    ->name('sales-orders.index');

Route::get('/sales-orders/create', [SalesOrderController::class, 'create'])
    ->middleware('permission:'.SystemPermission::SalesOrdersCreate->value)
    ->name('sales-orders.create');

Route::post('/sales-orders', [SalesOrderController::class, 'store'])
    ->middleware('permission:'.SystemPermission::SalesOrdersCreate->value)
    ->name('sales-orders.store');

Route::get('/sales-orders/{salesOrder}', [SalesOrderController::class, 'show'])
    ->middleware('permission:'.SystemPermission::SalesOrdersView->value)
    ->name('sales-orders.show');

Route::get('/sales-orders/{salesOrder}/edit', [SalesOrderController::class, 'edit'])
    ->middleware('permission:'.SystemPermission::SalesOrdersCreate->value)
    ->name('sales-orders.edit');

Route::put('/sales-orders/{salesOrder}', [SalesOrderController::class, 'update'])
    ->middleware('permission:'.SystemPermission::SalesOrdersCreate->value)
    ->name('sales-orders.update');

Route::post('/sales-orders/{salesOrder}/confirm', [SalesOrderController::class, 'confirm'])
    ->middleware('permission:'.SystemPermission::SalesOrdersCreate->value)
    ->name('sales-orders.confirm');

Route::post('/sales-orders/{salesOrder}/cancel-draft', [SalesOrderController::class, 'cancelDraft'])
    ->middleware('permission:'.SystemPermission::SalesOrdersCreate->value)
    ->name('sales-orders.cancel-draft');

Route::post('/sales-orders/{salesOrder}/approve-credit', [SalesOrderController::class, 'approveCredit'])
    ->middleware('permission:'.SystemPermission::SalesOrdersApproveCredit->value)
    ->name('sales-orders.approve-credit');

Route::post('/sales-orders/{salesOrder}/reject-credit', [SalesOrderController::class, 'rejectCredit'])
    ->middleware('permission:'.SystemPermission::SalesOrdersApproveCredit->value)
    ->name('sales-orders.reject-credit');

Route::post('/sales-orders/{salesOrder}/cancel', [SalesOrderController::class, 'cancel'])
    ->middleware('permission:'.SystemPermission::SalesOrdersCancel->value)
    ->name('sales-orders.cancel');

Route::post('/sales-orders/{salesOrder}/close', [SalesOrderController::class, 'close'])
    ->middleware('permission:'.SystemPermission::SalesOrdersClose->value)
    ->name('sales-orders.close');
