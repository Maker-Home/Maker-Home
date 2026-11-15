<?php

/*
 * The admin screens for rate limits (docs/design.md SEC-7, SEC-28, SEC-29): who is over a limit now, and
 * the blocked addresses with lifting one, and the form that blocks one, a page of its own that the
 * blocked addresses' page opens in a modal. App\Providers\AdminLimitsServiceProvider adds the
 * menu entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Limits\BlockAddress;
use App\Http\Controllers\Admin\Limits\ListBlockedAddresses;
use App\Http\Controllers\Admin\Limits\ListRateLimitHits;
use App\Http\Controllers\Admin\Limits\ShowBlockAddress;
use App\Http\Controllers\Admin\Limits\UnblockAddress;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/limits')->middleware(RequireSignIn::ALIAS)->name('admin.limits.')->group(function (): void {
    Route::get('/', ListRateLimitHits::class)->name('index');
    Route::get('/blocked', ListBlockedAddresses::class)->name('blocked');
    Route::get('/blocked/new', ShowBlockAddress::class)->name('blockForm');
    Route::post('/blocked', BlockAddress::class)->name('block');
    Route::delete('/blocked/{blockedAddressId}', UnblockAddress::class)->where('blockedAddressId', '[A-Za-z0-9]{22,64}')->name('unblock');
});
