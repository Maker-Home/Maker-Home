<?php

/*
 * The admin's Payment settings page (docs/design.md ADM-18, PAY-4, PAY-10): which payment plugin is
 * offered for what, and through which plugin each import source's payments are refunded. Each form saves
 * in place and asks a reauthentication. The menu entry is App\Providers\AdminPaymentSettingsServiceProvider's.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Money\PaymentSettings\SetImportedPaymentsPlugin;
use App\Http\Controllers\Admin\Money\PaymentSettings\SetPluginPriorities;
use App\Http\Controllers\Admin\Money\PaymentSettings\SetPluginUse;
use App\Http\Controllers\Admin\Money\PaymentSettings\ShowPaymentSettings;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/payment-settings')->middleware(RequireSignIn::ALIAS)->name('admin.paymentSettings.')->group(function (): void {
    Route::get('/', ShowPaymentSettings::class)->name('index');
    Route::post('/uses', SetPluginUse::class)->name('uses');
    Route::post('/priorities', SetPluginPriorities::class)->name('priorities');
    Route::post('/imported-payments', SetImportedPaymentsPlugin::class)->name('importedPayments');
});
