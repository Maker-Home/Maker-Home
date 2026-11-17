<?php

/*
 * The pictures of the Store's items (docs/design.md SVC-1, POR-20), open to anyone: one picture, read from
 * the API as the caller this browser is, a visitor or the person signed in, and passed on. The member's
 * Store, an item's page, the Donate page and the admin's Store draw them from here.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Store\ShowItemPicture;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22}';

Route::get('/store/pictures/{itemId}/{itemPictureId}', ShowItemPicture::class)->where(['itemId' => $id, 'itemPictureId' => $id])->name('store.picture');
