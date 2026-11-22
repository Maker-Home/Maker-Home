<?php

/*
 * The parts of a member's profile beyond their contact details (docs/design.md MEM-13, DIR-1): the
 * photo, added or replaced on a form of its own and removed from the profile, and the person's own
 * picture, which the account mark in the header draws, whether their Gravatar is
 * their picture where they gave none, and the values of the fields the organization defines for itself,
 * set on a form of their own. Every route passes the sign-in door,
 * and each is named under the profile's route, so the menu marks the profile while one is open. The
 * profile itself is routes/web/portal.php.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Profile\RemovePhoto;
use App\Http\Controllers\Portal\Profile\SetFields;
use App\Http\Controllers\Portal\Profile\SetGravatar;
use App\Http\Controllers\Portal\Profile\SetPhoto;
use App\Http\Controllers\Portal\Profile\ShowFieldsForm;
use App\Http\Controllers\Portal\Profile\ShowOwnPhoto;
use App\Http\Controllers\Portal\Profile\ShowPhotoForm;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('portal/profile')->middleware(RequireSignIn::ALIAS)->name('portal.profile.')->group(function (): void {
    Route::get('/photo', ShowOwnPhoto::class)->name('photo');
    Route::get('/photo/edit', ShowPhotoForm::class)->name('photo.edit');
    Route::put('/photo', SetPhoto::class)->name('photo.set');
    Route::delete('/photo', RemovePhoto::class)->name('photo.remove');
    Route::put('/gravatar', SetGravatar::class)->name('gravatar.set');
    Route::get('/fields/edit', ShowFieldsForm::class)->name('fields.edit');
    Route::put('/fields', SetFields::class)->name('fields.update');
});
