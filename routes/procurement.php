<?php

use App\Enums\SystemPermission;
use App\Http\Controllers\Procurement\GoodsReceiptController;
use App\Http\Controllers\Procurement\PurchaseOrderController;
use App\Http\Controllers\Procurement\SupplierInvoiceController;
use App\Http\Controllers\Procurement\SupplierPaymentController;
use Illuminate\Support\Facades\Route;

Route::get('/purchase-orders', [PurchaseOrderController::class, 'index'])
    ->middleware('permission:'.SystemPermission::PurchaseOrdersView->value)
    ->name('purchase-orders.index');

Route::get('/purchase-orders/create', [PurchaseOrderController::class, 'create'])
    ->middleware('permission:'.SystemPermission::PurchaseOrdersCreate->value)
    ->name('purchase-orders.create');

Route::post('/purchase-orders', [PurchaseOrderController::class, 'store'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::PurchaseOrdersCreate->value, 'idempotent'])
    ->name('purchase-orders.store');

Route::get('/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'show'])
    ->middleware('permission:'.SystemPermission::PurchaseOrdersView->value)
    ->name('purchase-orders.show');

Route::get('/purchase-orders/{purchaseOrder}/edit', [PurchaseOrderController::class, 'edit'])
    ->middleware('permission:'.SystemPermission::PurchaseOrdersCreate->value)
    ->name('purchase-orders.edit');

Route::put('/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'update'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::PurchaseOrdersCreate->value])
    ->name('purchase-orders.update');

Route::post('/purchase-orders/{purchaseOrder}/submit', [PurchaseOrderController::class, 'submit'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::PurchaseOrdersCreate->value])
    ->name('purchase-orders.submit');

Route::post('/purchase-orders/{purchaseOrder}/cancel-draft', [PurchaseOrderController::class, 'cancelDraft'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::PurchaseOrdersCreate->value])
    ->name('purchase-orders.cancel-draft');

Route::post('/purchase-orders/{purchaseOrder}/approve', [PurchaseOrderController::class, 'approve'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::PurchaseOrdersApprove->value])
    ->name('purchase-orders.approve');

Route::post('/purchase-orders/{purchaseOrder}/reject', [PurchaseOrderController::class, 'reject'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::PurchaseOrdersApprove->value])
    ->name('purchase-orders.reject');

Route::post('/purchase-orders/{purchaseOrder}/cancel', [PurchaseOrderController::class, 'cancel'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::PurchaseOrdersCancel->value])
    ->name('purchase-orders.cancel');

Route::post('/purchase-orders/{purchaseOrder}/close', [PurchaseOrderController::class, 'close'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::PurchaseOrdersClose->value])
    ->name('purchase-orders.close');

Route::get('/goods-receipts', [GoodsReceiptController::class, 'index'])
    ->middleware('permission:'.SystemPermission::GoodsReceiptsView->value)
    ->name('goods-receipts.index');

Route::get('/goods-receipts/create', [GoodsReceiptController::class, 'create'])
    ->middleware('permission:'.SystemPermission::GoodsReceiptsCreate->value)
    ->name('goods-receipts.create');

Route::post('/goods-receipts', [GoodsReceiptController::class, 'store'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::GoodsReceiptsCreate->value, 'idempotent'])
    ->name('goods-receipts.store');

Route::get('/goods-receipts/{goodsReceipt}', [GoodsReceiptController::class, 'show'])
    ->middleware('permission:'.SystemPermission::GoodsReceiptsView->value)
    ->name('goods-receipts.show');

Route::get('/goods-receipts/{goodsReceipt}/edit', [GoodsReceiptController::class, 'edit'])
    ->middleware('permission:'.SystemPermission::GoodsReceiptsCreate->value)
    ->name('goods-receipts.edit');

Route::put('/goods-receipts/{goodsReceipt}', [GoodsReceiptController::class, 'update'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::GoodsReceiptsCreate->value])
    ->name('goods-receipts.update');

Route::post('/goods-receipts/{goodsReceipt}/cancel', [GoodsReceiptController::class, 'cancel'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::GoodsReceiptsCreate->value])
    ->name('goods-receipts.cancel');

Route::post('/goods-receipts/{goodsReceipt}/post', [GoodsReceiptController::class, 'post'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::GoodsReceiptsPost->value])
    ->name('goods-receipts.post');

Route::post('/goods-receipts/{goodsReceipt}/cancel-posted', [GoodsReceiptController::class, 'cancelPosted'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::GoodsReceiptsCancelPosted->value])
    ->name('goods-receipts.cancel-posted');

Route::get('/supplier-invoices', [SupplierInvoiceController::class, 'index'])
    ->middleware('permission:'.SystemPermission::SupplierInvoicesView->value)
    ->name('supplier-invoices.index');

Route::get('/supplier-invoices/create', [SupplierInvoiceController::class, 'create'])
    ->middleware('permission:'.SystemPermission::SupplierInvoicesCreate->value)
    ->name('supplier-invoices.create');

Route::post('/supplier-invoices', [SupplierInvoiceController::class, 'store'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::SupplierInvoicesCreate->value, 'idempotent'])
    ->name('supplier-invoices.store');

Route::get('/supplier-invoices/{supplierInvoice}', [SupplierInvoiceController::class, 'show'])
    ->middleware('permission:'.SystemPermission::SupplierInvoicesView->value)
    ->name('supplier-invoices.show');

Route::get('/supplier-invoices/{supplierInvoice}/edit', [SupplierInvoiceController::class, 'edit'])
    ->middleware('permission:'.SystemPermission::SupplierInvoicesCreate->value)
    ->name('supplier-invoices.edit');

Route::put('/supplier-invoices/{supplierInvoice}', [SupplierInvoiceController::class, 'update'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::SupplierInvoicesCreate->value])
    ->name('supplier-invoices.update');

Route::post('/supplier-invoices/{supplierInvoice}/cancel', [SupplierInvoiceController::class, 'cancel'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::SupplierInvoicesCreate->value])
    ->name('supplier-invoices.cancel');

Route::post('/supplier-invoices/{supplierInvoice}/post', [SupplierInvoiceController::class, 'post'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::SupplierInvoicesPost->value])
    ->name('supplier-invoices.post');

Route::post('/supplier-invoices/{supplierInvoice}/void', [SupplierInvoiceController::class, 'void'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::SupplierInvoicesVoid->value])
    ->name('supplier-invoices.void');

Route::get('/supplier-payments', [SupplierPaymentController::class, 'index'])
    ->middleware('permission:'.SystemPermission::SupplierPaymentsView->value)
    ->name('supplier-payments.index');

Route::post('/supplier-invoices/{supplierInvoice}/payments', [SupplierPaymentController::class, 'store'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::SupplierPaymentsCreate->value, 'idempotent'])
    ->name('supplier-invoices.payments.store');

Route::post('/supplier-payments/{supplierPayment}/void', [SupplierPaymentController::class, 'void'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::SupplierPaymentsVoid->value])
    ->name('supplier-payments.void');
