<?php

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;
use Webkul\Halkode\Http\Controllers\CommissionRateController;
use Webkul\Halkode\Http\Controllers\InstallmentController;
use Webkul\Halkode\Http\Controllers\PaymentController;

$csrfMiddleware = array_values(array_filter([
    VerifyCsrfToken::class,
    ValidateCsrfToken::class,
    PreventRequestForgery::class,
], 'class_exists'));

Route::group(['middleware' => ['web']], function () use ($csrfMiddleware) {
    /**
     * Halk Öde payment routes
     */
    Route::get('/halkode-redirect', [PaymentController::class, 'redirect'])->name('halkode.redirect');

    Route::match(['get', 'post'], '/halkode-success', [PaymentController::class, 'success'])
        ->name('halkode.success')
        ->withoutMiddleware($csrfMiddleware);

    Route::match(['get', 'post'], '/halkode-cancel', [PaymentController::class, 'failure'])
        ->name('halkode.cancel')
        ->withoutMiddleware($csrfMiddleware);

    Route::get('/halkode-commissions', [CommissionRateController::class, 'index'])->name('halkode.commissions');

    Route::post('/halkode-installments', [InstallmentController::class, 'index'])->name('halkode.installments');

    Route::post('/halkode-callback', [PaymentController::class, 'callback'])
        ->name('halkode.callback')
        ->withoutMiddleware($csrfMiddleware);
});
