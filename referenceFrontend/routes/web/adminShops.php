<?php

/*
 * The admin pages of shops (docs/design.md ACC-29, D126): the list, the form that adds one or renames
 * one, and retiring.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Shops\ListShops;
use App\Http\Controllers\Admin\Shops\RetireShop;
use App\Http\Controllers\Admin\Shops\SaveShop;
use App\Http\Controllers\Admin\Shops\ShowShopForm;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/shops')->middleware(RequireSignIn::ALIAS)->name('admin.shops.')->group(function () use ($id): void {
    Route::get('/', ListShops::class)->name('index');
    Route::get('/new', ShowShopForm::class)->name('new');
    Route::post('/', SaveShop::class)->name('add');
    Route::get('/{shopId}/rename', ShowShopForm::class)->where('shopId', $id)->name('rename');
    Route::patch('/{shopId}', SaveShop::class)->where('shopId', $id)->name('change');
    Route::delete('/{shopId}', RetireShop::class)->where('shopId', $id)->name('retire');
});
