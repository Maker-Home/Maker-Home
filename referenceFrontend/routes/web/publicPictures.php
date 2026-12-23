<?php

/*
 * A program's and an item's picture at the API's own path under the frontend's address (SEC-62): the
 * address the server hands to each place a session is posted, and the one a visitor's pages and the Open
 * Graph tags draw. It is fetched by outside places and by people who are not signed in, so it stands
 * outside the steps of the web group, which every file here is loaded under, starts and reads no session
 * and no sign-in, sets no cookie, and reads the picture as nobody. A signed-in person's pages draw these
 * pictures through the pictures' one address, by their own credentials.
 */

declare(strict_types=1);

use App\Http\Controllers\Pictures\ShowPublicPicture;
use App\Support\Kit\PictureUrl;
use Illuminate\Support\Facades\Route;

Route::get('/{path}', ShowPublicPicture::class)->where('path', PictureUrl::PUBLIC_PATTERN)->withoutMiddleware('web')->name('pictures.public');
