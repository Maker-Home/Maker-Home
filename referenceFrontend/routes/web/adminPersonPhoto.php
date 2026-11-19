<?php

/*
 * A person's photo on the admin screens (docs/design.md MEM-13): from the Details card of the person's
 * page, the form that adds or changes it, the photo sent, and its removal. Every route passes the sign-in
 * door.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\People\RemovePersonPhoto;
use App\Http\Controllers\Admin\People\SetPersonPhoto;
use App\Http\Controllers\Admin\People\ShowPersonPhotoForm;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/people/{personId}')->middleware(RequireSignIn::ALIAS)->where(['personId' => '[A-Za-z0-9]{22}'])->name('admin.people.')->group(function (): void {
    Route::get('/photo/edit', ShowPersonPhotoForm::class)->name('photo.edit');
    Route::put('/photo', SetPersonPhoto::class)->name('photo.set');
    Route::delete('/photo', RemovePersonPhoto::class)->name('photo.remove');
});
