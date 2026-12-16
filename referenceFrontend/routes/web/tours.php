<?php

/*
 * The guided tours (docs/design.md POR-21, API-27): the presses the page's script sends, behind the
 * sign-in door, to keep with the signed-in person that they took a tour (App\Http\Controllers\Tours\
 * KeepTourTaken) and that they did the practice class (App\Http\Controllers\Portal\Teaching\Practice\
 * KeepPracticeDone), each in this frontend's app data for the person.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Teaching\Practice\KeepPracticeDone;
use App\Http\Controllers\Tours\KeepTourTaken;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('tours')->middleware(RequireSignIn::ALIAS)->name('tours.')->group(function (): void {
    Route::post('/taken', KeepTourTaken::class)->name('taken');
    Route::post('/practice-done', KeepPracticeDone::class)->name('practiceDone');
});
