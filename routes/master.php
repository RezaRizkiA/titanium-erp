<?php

use App\Http\Controllers\Master\CategoryController;
use App\Http\Controllers\Master\CustomerController;
use App\Http\Controllers\Master\ProductController;
use App\Http\Controllers\Master\SupplierController;
use App\Http\Controllers\Master\UomController;
use App\Http\Controllers\Master\WarehouseController;
use Illuminate\Support\Facades\Route;

Route::get('/warehouses', [WarehouseController::class, 'index'])
    ->middleware('permission:warehouses.view')
    ->name('warehouses.index');

Route::post('/warehouses', [WarehouseController::class, 'store'])
    ->middleware(['throttle:erp-writes', 'permission:warehouses.create'])
    ->name('warehouses.store');

Route::put('/warehouses/{warehouse}', [WarehouseController::class, 'update'])
    ->middleware(['throttle:erp-writes', 'permission:warehouses.update'])
    ->name('warehouses.update');

Route::patch('/warehouses/{warehouse}/toggle-status', [WarehouseController::class, 'toggleStatus'])
    ->middleware(['throttle:erp-writes', 'permission:warehouses.update'])
    ->name('warehouses.toggle-status');

Route::get('/categories', [CategoryController::class, 'index'])
    ->middleware('permission:categories.view')
    ->name('categories.index');

Route::post('/categories', [CategoryController::class, 'store'])
    ->middleware(['throttle:erp-writes', 'permission:categories.create'])
    ->name('categories.store');

Route::put('/categories/{category}', [CategoryController::class, 'update'])
    ->middleware(['throttle:erp-writes', 'permission:categories.update'])
    ->name('categories.update');

Route::patch('/categories/{category}/toggle-status', [CategoryController::class, 'toggleStatus'])
    ->middleware(['throttle:erp-writes', 'permission:categories.update'])
    ->name('categories.toggle-status');

Route::get('/uoms', [UomController::class, 'index'])
    ->middleware('permission:uoms.view')
    ->name('uoms.index');

Route::post('/uoms', [UomController::class, 'store'])
    ->middleware(['throttle:erp-writes', 'permission:uoms.create'])
    ->name('uoms.store');

Route::put('/uoms/{uom}', [UomController::class, 'update'])
    ->middleware(['throttle:erp-writes', 'permission:uoms.update'])
    ->name('uoms.update');

Route::patch('/uoms/{uom}/toggle-status', [UomController::class, 'toggleStatus'])
    ->middleware(['throttle:erp-writes', 'permission:uoms.update'])
    ->name('uoms.toggle-status');

Route::get('/products', [ProductController::class, 'index'])
    ->middleware('permission:products.view')
    ->name('products.index');

Route::post('/products', [ProductController::class, 'store'])
    ->middleware(['throttle:erp-writes', 'permission:products.create'])
    ->name('products.store');

Route::put('/products/{product}', [ProductController::class, 'update'])
    ->middleware(['throttle:erp-writes', 'permission:products.update'])
    ->name('products.update');

Route::patch('/products/{product}/toggle-status', [ProductController::class, 'toggleStatus'])
    ->middleware(['throttle:erp-writes', 'permission:products.update'])
    ->name('products.toggle-status');

Route::get('/suppliers', [SupplierController::class, 'index'])
    ->middleware('permission:suppliers.view')
    ->name('suppliers.index');

Route::post('/suppliers', [SupplierController::class, 'store'])
    ->middleware(['throttle:erp-writes', 'permission:suppliers.create'])
    ->name('suppliers.store');

Route::put('/suppliers/{supplier}', [SupplierController::class, 'update'])
    ->middleware(['throttle:erp-writes', 'permission:suppliers.update'])
    ->name('suppliers.update');

Route::patch('/suppliers/{supplier}/toggle-status', [SupplierController::class, 'toggleStatus'])
    ->middleware(['throttle:erp-writes', 'permission:suppliers.update'])
    ->name('suppliers.toggle-status');

Route::get('/customers', [CustomerController::class, 'index'])
    ->middleware('permission:customers.view')
    ->name('customers.index');

Route::post('/customers', [CustomerController::class, 'store'])
    ->middleware(['throttle:erp-writes', 'permission:customers.create'])
    ->name('customers.store');

Route::put('/customers/{customer}', [CustomerController::class, 'update'])
    ->middleware(['throttle:erp-writes', 'permission:customers.update'])
    ->name('customers.update');

Route::patch('/customers/{customer}/toggle-status', [CustomerController::class, 'toggleStatus'])
    ->middleware(['throttle:erp-writes', 'permission:customers.update'])
    ->name('customers.toggle-status');

Route::patch('/customers/{customer}/credit-terms', [CustomerController::class, 'updateCreditTerms'])
    ->middleware(['throttle:erp-writes', 'permission:customers.manage-credit'])
    ->name('customers.update-credit-terms');
