<?php

/*
 * The admin's discount codes (docs/design.md PAY-17): the list, one code with its newest claims, every
 * claim of a code, a claim released, and a code created, edited or ended now.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Money\DiscountCodes\CreateDiscountCode;
use App\Http\Controllers\Admin\Money\DiscountCodes\EditDiscountCode;
use App\Http\Controllers\Admin\Money\DiscountCodes\EndDiscountCode;
use App\Http\Controllers\Admin\Money\DiscountCodes\ListDiscountCodeClaims;
use App\Http\Controllers\Admin\Money\DiscountCodes\ListDiscountCodes;
use App\Http\Controllers\Admin\Money\DiscountCodes\ReleaseDiscountCodeClaim;
use App\Http\Controllers\Admin\Money\DiscountCodes\ShowCreateDiscountCode;
use App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode;
use App\Http\Controllers\Admin\Money\DiscountCodes\ShowEditDiscountCode;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/discountCodes')->middleware(RequireSignIn::ALIAS)->name('admin.discountCodes.')->group(function () use ($id): void {
    Route::get('/', ListDiscountCodes::class)->name('index');
    Route::get('/new', ShowCreateDiscountCode::class)->name('create');
    Route::post('/', CreateDiscountCode::class)->name('store');
    Route::get('/{discountCodeId}', ShowDiscountCode::class)->where('discountCodeId', $id)->name('show');
    Route::get('/{discountCodeId}/edit', ShowEditDiscountCode::class)->where('discountCodeId', $id)->name('edit');
    Route::post('/{discountCodeId}', EditDiscountCode::class)->where('discountCodeId', $id)->name('update');
    Route::post('/{discountCodeId}/end', EndDiscountCode::class)->where('discountCodeId', $id)->name('end');
    Route::get('/{discountCodeId}/claims', ListDiscountCodeClaims::class)->where('discountCodeId', $id)->name('claims');
    Route::post('/{discountCodeId}/claims/{discountCodeClaimId}/release', ReleaseDiscountCodeClaim::class)->where(['discountCodeId' => $id, 'discountCodeClaimId' => $id])->name('release');
});
