<?php

/*
 * A person's orientation photo on the admin screens (docs/design.md MEM-13, MEM-18): from the Orientation
 * photo card of the person's page, the form that adds or replaces it, and the photo sent. Nothing removes
 * it. Every route passes the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\People\SetOrientationPhoto;
use App\Http\Controllers\Admin\People\ShowOrientationPhotoForm;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/people/{personId}')->middleware(RequireSignIn::ALIAS)->where(['personId' => '[A-Za-z0-9]{22}'])->name('admin.people.')->group(function (): void {
    Route::get('/orientationPhoto/edit', ShowOrientationPhotoForm::class)->name('orientationPhoto.edit');
    Route::put('/orientationPhoto', SetOrientationPhoto::class)->name('orientationPhoto.set');
});
