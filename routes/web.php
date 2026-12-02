<?php

use App\Http\Controllers\ConverterController;
use App\Http\Controllers\SubscriptionController;
use Illuminate\Support\Facades\Route;

// Main converter workspace (SSR Blade + interactive frontend)
Route::get('/', [ConverterController::class, 'index'])->name('converter.index');
Route::get('/r/{token}', [ConverterController::class, 'index'])
    ->where('token', '[a-f0-9]{16,32}')
    ->name('converter.show');

// Conversion & per-UUID history endpoints (CSRF-protected web routes)
Route::post('/convert', [ConverterController::class, 'store'])->name('converter.store');
Route::get('/history', [ConverterController::class, 'history'])->name('converter.history');
Route::get('/records/{token}', [ConverterController::class, 'showRecord'])
    ->where('token', '[a-f0-9]{16,32}')
    ->name('converter.record');
Route::delete('/records/{token}', [ConverterController::class, 'destroy'])
    ->where('token', '[a-f0-9]{16,32}')
    ->name('converter.destroy');

// Public HTTP subscription & download endpoints for proxy clients
Route::get('/sub/{token}/{format?}', [SubscriptionController::class, 'show'])
    ->where('token', '[a-f0-9]{16,32}')
    ->where('format', '[a-zA-Z0-9._-]+')
    ->name('subscription.show');
