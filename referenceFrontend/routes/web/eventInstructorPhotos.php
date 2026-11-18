<?php

/*
 * The photo each instructor of an event gave, which a class's page draws beside their name
 * (App\Http\Controllers\Public\Events\ShowInstructorPhoto): open to a visitor and to a person signed in
 * alike, since the server decides who is given it.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Events\ShowInstructorPhoto;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::get('/events/{eventId}/instructors/{personId}/photo', ShowInstructorPhoto::class)
    ->where(['eventId' => $id, 'personId' => '[A-Za-z0-9]{22}'])->name('events.instructorPhoto');
