<?php

use App\Http\Controllers\Admin\UserController;
use Illuminate\Support\Facades\Route;

Route::get('/users', [UserController::class, 'index'])
    ->middleware('permission:users.view')
    ->name('users.index');

Route::post('/users', [UserController::class, 'store'])
    ->middleware('permission:users.create')
    ->name('users.store');

Route::put('/users/{user}', [UserController::class, 'update'])
    ->middleware('permission:users.update')
    ->name('users.update');

Route::patch('/users/{user}/toggle-status', [UserController::class, 'toggleStatus'])
    ->middleware('permission:users.update')
    ->name('users.toggle-status');

Route::post('/users/{user}/reset-password', [UserController::class, 'resetPassword'])
    ->middleware('permission:users.update')
    ->name('users.reset-password');
