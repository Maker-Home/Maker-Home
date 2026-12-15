<?php

/*
 * The one address of the pictures the API gives as the URL of their read (App\Http\Controllers\Photos\ShowPhoto):
 * a person's photo, an instructor's photo, a roster's photo, the photo of who is in the building, a picture of a
 * reimbursement request's receipt, and a session's, a program's and an item's picture, open to a visitor and to a
 * person signed in alike, since the server decides who is given each.
 */

declare(strict_types=1);

use App\Http\Controllers\Photos\ShowPhoto;
use App\Support\Kit\PictureUrl;
use Illuminate\Support\Facades\Route;

Route::get(PictureUrl::PREFIX.'{path}', ShowPhoto::class)->where('path', PictureUrl::PATTERN)->name('photos.show');
