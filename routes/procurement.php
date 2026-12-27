<?php

use App\Enums\SystemPermission;
use App\Http\Controllers\Procurement\PurchaseOrderController;
use Illuminate\Support\Facades\Route;

Route::get('/purchase-orders', [PurchaseOrderController::class, 'index'])
    ->middleware('permission:'.SystemPermission::PurchaseOrdersView->value)
    ->name('purchase-orders.index');

Route::get('/purchase-orders/create', [PurchaseOrderController::class, 'create'])
    ->middleware('permission:'.SystemPermission::PurchaseOrdersCreate->value)
    ->name('purchase-orders.create');

Route::post('/purchase-orders', [PurchaseOrderController::class, 'store'])
    ->middleware('permission:'.SystemPermission::PurchaseOrdersCreate->value)
    ->name('purchase-orders.store');

Route::get('/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'show'])
    ->middleware('permission:'.SystemPermission::PurchaseOrdersView->value)
    ->name('purchase-orders.show');

Route::get('/purchase-orders/{purchaseOrder}/edit', [PurchaseOrderController::class, 'edit'])
    ->middleware('permission:'.SystemPermission::PurchaseOrdersCreate->value)
    ->name('purchase-orders.edit');

Route::put('/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'update'])
    ->middleware('permission:'.SystemPermission::PurchaseOrdersCreate->value)
    ->name('purchase-orders.update');

Route::post('/purchase-orders/{purchaseOrder}/submit', [PurchaseOrderController::class, 'submit'])
    ->middleware('permission:'.SystemPermission::PurchaseOrdersCreate->value)
    ->name('purchase-orders.submit');

Route::post('/purchase-orders/{purchaseOrder}/cancel-draft', [PurchaseOrderController::class, 'cancelDraft'])
    ->middleware('permission:'.SystemPermission::PurchaseOrdersCreate->value)
    ->name('purchase-orders.cancel-draft');

Route::post('/purchase-orders/{purchaseOrder}/approve', [PurchaseOrderController::class, 'approve'])
    ->middleware('permission:'.SystemPermission::PurchaseOrdersApprove->value)
    ->name('purchase-orders.approve');

Route::post('/purchase-orders/{purchaseOrder}/reject', [PurchaseOrderController::class, 'reject'])
    ->middleware('permission:'.SystemPermission::PurchaseOrdersApprove->value)
    ->name('purchase-orders.reject');

Route::post('/purchase-orders/{purchaseOrder}/cancel', [PurchaseOrderController::class, 'cancel'])
    ->middleware('permission:'.SystemPermission::PurchaseOrdersCancel->value)
    ->name('purchase-orders.cancel');

Route::post('/purchase-orders/{purchaseOrder}/close', [PurchaseOrderController::class, 'close'])
    ->middleware('permission:'.SystemPermission::PurchaseOrdersClose->value)
    ->name('purchase-orders.close');
