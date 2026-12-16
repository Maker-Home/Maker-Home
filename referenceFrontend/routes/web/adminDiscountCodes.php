<?php

/*
 * The admin's discount codes (docs/design.md PAY-17, D317): the list, a new code's page and its Create, one
 * code's page, which is its form, with every claim of it, its Save, a claim released, and a code ended now.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Money\DiscountCodes\ChangeDiscountCode;
use App\Http\Controllers\Admin\Money\DiscountCodes\CreateDiscountCode;
use App\Http\Controllers\Admin\Money\DiscountCodes\EndDiscountCode;
use App\Http\Controllers\Admin\Money\DiscountCodes\ListDiscountCodes;
use App\Http\Controllers\Admin\Money\DiscountCodes\ReleaseDiscountCodeClaim;
use App\Http\Controllers\Admin\Money\DiscountCodes\ShowCreateDiscountCode;
use App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin/discount-codes')->middleware(RequireSignIn::ALIAS)->name('admin.discountCodes.')->group(function () use ($id): void {
    Route::get('/', ListDiscountCodes::class)->name('index');
    Route::get('/new', ShowCreateDiscountCode::class)->name('create');
    Route::post('/', CreateDiscountCode::class)->name('store');
    Route::get('/{discountCodeId}', ShowDiscountCode::class)->where('discountCodeId', $id)->name('show');
    Route::patch('/{discountCodeId}', ChangeDiscountCode::class)->where('discountCodeId', $id)->name('change');
    Route::post('/{discountCodeId}/end', EndDiscountCode::class)->where('discountCodeId', $id)->name('end');
    Route::post('/{discountCodeId}/claims/{discountCodeClaimId}/release', ReleaseDiscountCodeClaim::class)->where(['discountCodeId' => $id, 'discountCodeClaimId' => $id])->name('release');
});
