<?php

/*
 * The admin screens for the organization's own profile fields (docs/design.md MEM-13): the fields listed;
 * New profile field, a page that is its form, sent to its own address; one field's page, which is its form,
 * saved to its own address; and a field deleted.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\ProfileFields\ChangeProfileField;
use App\Http\Controllers\Admin\ProfileFields\CreateProfileField;
use App\Http\Controllers\Admin\ProfileFields\ListProfileFields;
use App\Http\Controllers\Admin\ProfileFields\RetireProfileField;
use App\Http\Controllers\Admin\ProfileFields\ShowCreateProfileField;
use App\Http\Controllers\Admin\ProfileFields\ShowProfileField;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

// A field's key, as the API names a field: a lower-case letter, then letters and digits.
$key = '[a-z][A-Za-z0-9]{0,39}';

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function () use ($key): void {
    Route::get('/profile-fields', ListProfileFields::class)->name('profileFields.index');
    Route::get('/profile-fields/new', ShowCreateProfileField::class)->name('profileFields.create');
    Route::post('/profile-fields/new', CreateProfileField::class)->name('profileFields.store');
    Route::get('/profile-fields/{profileFieldKey}', ShowProfileField::class)->where('profileFieldKey', $key)->name('profileFields.show');
    Route::patch('/profile-fields/{profileFieldKey}', ChangeProfileField::class)->where('profileFieldKey', $key)->name('profileFields.change');
    Route::delete('/profile-fields/{profileFieldKey}', RetireProfileField::class)->where('profileFieldKey', $key)->name('profileFields.retire');
});
