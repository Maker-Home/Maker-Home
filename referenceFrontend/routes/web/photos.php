<?php

/*
 * The one address of the pictures the API gives as the address of their read (App\Http\Controllers\Photos\ShowPhoto):
 * a person's photo, an instructor's photo, a roster's photo and the photo of who is in the
 * building, open to a visitor and to a person signed in alike, since the server decides who is given each.
 */

declare(strict_types=1);

use App\Http\Controllers\Photos\ShowPhoto;
use App\Support\Kit\PhotoAddress;
use Illuminate\Support\Facades\Route;

Route::get(PhotoAddress::PREFIX.'{path}', ShowPhoto::class)->where('path', PhotoAddress::PATTERN)->name('photos.show');
