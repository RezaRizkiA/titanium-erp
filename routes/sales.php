<?php

use App\Enums\SystemPermission;
use App\Http\Controllers\Sales\CustomerPaymentController;
use App\Http\Controllers\Sales\DeliveryOrderController;
use App\Http\Controllers\Sales\SalesInvoiceController;
use App\Http\Controllers\Sales\SalesOrderController;
use Illuminate\Support\Facades\Route;

Route::get('/sales-orders', [SalesOrderController::class, 'index'])
    ->middleware('permission:'.SystemPermission::SalesOrdersView->value)
    ->name('sales-orders.index');

Route::get('/sales-orders/create', [SalesOrderController::class, 'create'])
    ->middleware('permission:'.SystemPermission::SalesOrdersCreate->value)
    ->name('sales-orders.create');

Route::post('/sales-orders', [SalesOrderController::class, 'store'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::SalesOrdersCreate->value, 'idempotent'])
    ->name('sales-orders.store');

Route::get('/sales-orders/{salesOrder}', [SalesOrderController::class, 'show'])
    ->middleware('permission:'.SystemPermission::SalesOrdersView->value)
    ->name('sales-orders.show');

Route::get('/sales-orders/{salesOrder}/edit', [SalesOrderController::class, 'edit'])
    ->middleware('permission:'.SystemPermission::SalesOrdersCreate->value)
    ->name('sales-orders.edit');

Route::put('/sales-orders/{salesOrder}', [SalesOrderController::class, 'update'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::SalesOrdersCreate->value])
    ->name('sales-orders.update');

Route::post('/sales-orders/{salesOrder}/confirm', [SalesOrderController::class, 'confirm'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::SalesOrdersCreate->value])
    ->name('sales-orders.confirm');

Route::post('/sales-orders/{salesOrder}/cancel-draft', [SalesOrderController::class, 'cancelDraft'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::SalesOrdersCreate->value])
    ->name('sales-orders.cancel-draft');

Route::post('/sales-orders/{salesOrder}/approve-credit', [SalesOrderController::class, 'approveCredit'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::SalesOrdersApproveCredit->value])
    ->name('sales-orders.approve-credit');

Route::post('/sales-orders/{salesOrder}/reject-credit', [SalesOrderController::class, 'rejectCredit'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::SalesOrdersApproveCredit->value])
    ->name('sales-orders.reject-credit');

Route::post('/sales-orders/{salesOrder}/cancel', [SalesOrderController::class, 'cancel'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::SalesOrdersCancel->value])
    ->name('sales-orders.cancel');

Route::post('/sales-orders/{salesOrder}/close', [SalesOrderController::class, 'close'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::SalesOrdersClose->value])
    ->name('sales-orders.close');

Route::get('/delivery-orders', [DeliveryOrderController::class, 'index'])
    ->middleware('permission:'.SystemPermission::DeliveryOrdersView->value)
    ->name('delivery-orders.index');

Route::get('/delivery-orders/create', [DeliveryOrderController::class, 'create'])
    ->middleware('permission:'.SystemPermission::DeliveryOrdersCreate->value)
    ->name('delivery-orders.create');

Route::post('/delivery-orders', [DeliveryOrderController::class, 'store'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::DeliveryOrdersCreate->value, 'idempotent'])
    ->name('delivery-orders.store');

Route::get('/delivery-orders/{deliveryOrder}', [DeliveryOrderController::class, 'show'])
    ->middleware('permission:'.SystemPermission::DeliveryOrdersView->value)
    ->name('delivery-orders.show');

Route::get('/delivery-orders/{deliveryOrder}/edit', [DeliveryOrderController::class, 'edit'])
    ->middleware('permission:'.SystemPermission::DeliveryOrdersCreate->value)
    ->name('delivery-orders.edit');

Route::put('/delivery-orders/{deliveryOrder}', [DeliveryOrderController::class, 'update'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::DeliveryOrdersCreate->value])
    ->name('delivery-orders.update');

Route::post('/delivery-orders/{deliveryOrder}/cancel', [DeliveryOrderController::class, 'cancel'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::DeliveryOrdersCreate->value])
    ->name('delivery-orders.cancel');

Route::post('/delivery-orders/{deliveryOrder}/post', [DeliveryOrderController::class, 'post'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::DeliveryOrdersPost->value])
    ->name('delivery-orders.post');

Route::post('/delivery-orders/{deliveryOrder}/cancel-posted', [DeliveryOrderController::class, 'cancelPosted'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::DeliveryOrdersCancelPosted->value])
    ->name('delivery-orders.cancel-posted');

Route::get('/sales-invoices', [SalesInvoiceController::class, 'index'])
    ->middleware('permission:'.SystemPermission::SalesInvoicesView->value)
    ->name('sales-invoices.index');

Route::get('/sales-invoices/create', [SalesInvoiceController::class, 'create'])
    ->middleware('permission:'.SystemPermission::SalesInvoicesCreate->value)
    ->name('sales-invoices.create');

Route::post('/sales-invoices', [SalesInvoiceController::class, 'store'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::SalesInvoicesCreate->value, 'idempotent'])
    ->name('sales-invoices.store');

Route::get('/sales-invoices/{salesInvoice}', [SalesInvoiceController::class, 'show'])
    ->middleware('permission:'.SystemPermission::SalesInvoicesView->value)
    ->name('sales-invoices.show');

Route::get('/sales-invoices/{salesInvoice}/edit', [SalesInvoiceController::class, 'edit'])
    ->middleware('permission:'.SystemPermission::SalesInvoicesCreate->value)
    ->name('sales-invoices.edit');

Route::put('/sales-invoices/{salesInvoice}', [SalesInvoiceController::class, 'update'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::SalesInvoicesCreate->value])
    ->name('sales-invoices.update');

Route::post('/sales-invoices/{salesInvoice}/cancel', [SalesInvoiceController::class, 'cancel'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::SalesInvoicesCreate->value])
    ->name('sales-invoices.cancel');

Route::post('/sales-invoices/{salesInvoice}/post', [SalesInvoiceController::class, 'post'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::SalesInvoicesPost->value])
    ->name('sales-invoices.post');

Route::post('/sales-invoices/{salesInvoice}/void', [SalesInvoiceController::class, 'void'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::SalesInvoicesVoid->value])
    ->name('sales-invoices.void');

Route::get('/customer-payments', [CustomerPaymentController::class, 'index'])
    ->middleware('permission:'.SystemPermission::CustomerPaymentsView->value)
    ->name('customer-payments.index');

Route::post('/sales-invoices/{salesInvoice}/payments', [CustomerPaymentController::class, 'store'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::CustomerPaymentsCreate->value, 'idempotent'])
    ->name('sales-invoices.payments.store');

Route::post('/customer-payments/{customerPayment}/void', [CustomerPaymentController::class, 'void'])
    ->middleware(['throttle:erp-writes', 'permission:'.SystemPermission::CustomerPaymentsVoid->value])
    ->name('customer-payments.void');
