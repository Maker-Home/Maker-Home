<?php

/*
 * The admin screens for the organization's own profile fields (docs/design.md MEM-13): the fields listed,
 * one made, changed and deleted. Each form is a page of its own that the list opens in a modal.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\ProfileFields\ChangeProfileField;
use App\Http\Controllers\Admin\ProfileFields\CreateProfileField;
use App\Http\Controllers\Admin\ProfileFields\ListProfileFields;
use App\Http\Controllers\Admin\ProfileFields\RetireProfileField;
use App\Http\Controllers\Admin\ProfileFields\ShowCreateProfileField;
use App\Http\Controllers\Admin\ProfileFields\ShowEditProfileField;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function (): void {
    Route::get('/profileFields', ListProfileFields::class)->name('profileFields.index');
    Route::get('/profileFields/new', ShowCreateProfileField::class)->name('profileFields.create');
    Route::post('/profileFields', CreateProfileField::class)->name('profileFields.store');
    Route::get('/profileFields/{profileFieldKey}/edit', ShowEditProfileField::class)->name('profileFields.edit');
    Route::patch('/profileFields/{profileFieldKey}', ChangeProfileField::class)->name('profileFields.change');
    Route::delete('/profileFields/{profileFieldKey}', RetireProfileField::class)->name('profileFields.retire');
});
