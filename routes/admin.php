<?php

use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\CompanyProfileController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\UserController;
use Illuminate\Support\Facades\Route;

Route::get('/users', [UserController::class, 'index'])
    ->middleware('permission:users.view')
    ->name('users.index');

Route::post('/users', [UserController::class, 'store'])
    ->middleware(['throttle:erp-writes', 'permission:users.create'])
    ->name('users.store');

Route::put('/users/{user}', [UserController::class, 'update'])
    ->middleware(['throttle:erp-writes', 'permission:users.update'])
    ->name('users.update');

Route::patch('/users/{user}/toggle-status', [UserController::class, 'toggleStatus'])
    ->middleware(['throttle:erp-writes', 'permission:users.update'])
    ->name('users.toggle-status');

Route::post('/users/{user}/reset-password', [UserController::class, 'resetPassword'])
    ->middleware(['throttle:erp-writes', 'permission:users.update'])
    ->name('users.reset-password');

Route::get('/roles', [RoleController::class, 'index'])
    ->middleware('permission:roles.view')
    ->name('roles.index');

Route::post('/roles', [RoleController::class, 'store'])
    ->middleware(['throttle:erp-writes', 'permission:roles.manage'])
    ->name('roles.store');

Route::put('/roles/{role}', [RoleController::class, 'update'])
    ->middleware(['throttle:erp-writes', 'permission:roles.manage'])
    ->name('roles.update');

Route::delete('/roles/{role}', [RoleController::class, 'destroy'])
    ->middleware(['throttle:erp-writes', 'permission:roles.manage'])
    ->name('roles.destroy');

Route::get('/company-profile', [CompanyProfileController::class, 'edit'])
    ->middleware('permission:company-profile.view')
    ->name('company-profile.edit');

Route::post('/company-profile', [CompanyProfileController::class, 'update'])
    ->middleware(['throttle:erp-writes', 'permission:company-profile.update'])
    ->name('company-profile.update');

Route::delete('/company-profile/logo', [CompanyProfileController::class, 'destroyLogo'])
    ->middleware(['throttle:erp-writes', 'permission:company-profile.update'])
    ->name('company-profile.destroy-logo');

Route::get('/audit-logs', [AuditLogController::class, 'index'])
    ->middleware('permission:audit-logs.view')
    ->name('audit-logs.index');
