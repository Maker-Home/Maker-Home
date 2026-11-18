<?php

/*
 * The pictures of the Store's items as anyone may see them (docs/design.md SVC-1, POR-20, SEC-62): one
 * picture, read from the API with no person's token and passed on, to be kept for a year. The route stands
 * outside the steps of the web group, which every file here is loaded under (bootstrap/app.php), so it
 * starts and reads no session and no sign-in, sets no cookie, and answers a signed-in member exactly as a
 * visitor. Every picture of an item is public, offered or not, so this is the one address of a picture:
 * the member's Store, an item's page, the Donate page and the admin's Store all draw their pictures from here.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Store\ShowItemPicture;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22}';

Route::get('/store/pictures/{itemId}/{itemPictureId}', ShowItemPicture::class)->where(['itemId' => $id, 'itemPictureId' => $id])
    ->withoutMiddleware('web')->name('store.picture');
