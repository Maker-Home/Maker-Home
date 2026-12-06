<?php

/*
 * An event's, a course's and an item's picture at the API's own path under the frontend's address
 * (App\Http\Controllers\Pictures\ShowPublicPicture, docs/design.md SEC-62): the address the server hands to
 * each place an event is posted, and the one a visitor's pages and the Open Graph tags draw. It is fetched by
 * outside places and by people who are not signed in, so it stands outside the steps of the web group, which
 * every file here is loaded under (bootstrap/app.php), starts and reads no session and no sign-in, sets no
 * cookie, and reads the picture as nobody. A signed-in person's pages draw these pictures through the
 * pictures' one address (routes/web/photos.php), by their own credentials.
 */

declare(strict_types=1);

use App\Http\Controllers\Pictures\ShowPublicPicture;
use App\Support\Kit\PictureAddress;
use Illuminate\Support\Facades\Route;

Route::get('/{path}', ShowPublicPicture::class)->where('path', PictureAddress::PUBLIC_PATTERN)->withoutMiddleware('web')->name('pictures.public');
