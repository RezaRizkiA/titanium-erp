<?php

use App\Enums\SystemPermission;
use App\Http\Controllers\Procurement\GoodsReceiptController;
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

Route::get('/goods-receipts', [GoodsReceiptController::class, 'index'])
    ->middleware('permission:'.SystemPermission::GoodsReceiptsView->value)
    ->name('goods-receipts.index');

Route::get('/goods-receipts/create', [GoodsReceiptController::class, 'create'])
    ->middleware('permission:'.SystemPermission::GoodsReceiptsCreate->value)
    ->name('goods-receipts.create');

Route::post('/goods-receipts', [GoodsReceiptController::class, 'store'])
    ->middleware('permission:'.SystemPermission::GoodsReceiptsCreate->value)
    ->name('goods-receipts.store');

Route::get('/goods-receipts/{goodsReceipt}', [GoodsReceiptController::class, 'show'])
    ->middleware('permission:'.SystemPermission::GoodsReceiptsView->value)
    ->name('goods-receipts.show');

Route::get('/goods-receipts/{goodsReceipt}/edit', [GoodsReceiptController::class, 'edit'])
    ->middleware('permission:'.SystemPermission::GoodsReceiptsCreate->value)
    ->name('goods-receipts.edit');

Route::put('/goods-receipts/{goodsReceipt}', [GoodsReceiptController::class, 'update'])
    ->middleware('permission:'.SystemPermission::GoodsReceiptsCreate->value)
    ->name('goods-receipts.update');

Route::post('/goods-receipts/{goodsReceipt}/cancel', [GoodsReceiptController::class, 'cancel'])
    ->middleware('permission:'.SystemPermission::GoodsReceiptsCreate->value)
    ->name('goods-receipts.cancel');

Route::post('/goods-receipts/{goodsReceipt}/post', [GoodsReceiptController::class, 'post'])
    ->middleware('permission:'.SystemPermission::GoodsReceiptsPost->value)
    ->name('goods-receipts.post');

Route::post('/goods-receipts/{goodsReceipt}/cancel-posted', [GoodsReceiptController::class, 'cancelPosted'])
    ->middleware('permission:'.SystemPermission::GoodsReceiptsCancelPosted->value)
    ->name('goods-receipts.cancel-posted');
