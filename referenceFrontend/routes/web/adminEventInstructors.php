<?php

/*
 * Who teaches an event, on the admins' page of it (App\Http\Controllers\Admin\Events\ShowEvent,
 * docs/design.md EVT-11): adding a person, from the form of a class's choice of its course's instructors or from the
 * page that finds a person for an event with no course, and taking one off. Each is behind the sign-in
 * door, and the API says who may.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Events\AddEventInstructor;
use App\Http\Controllers\Admin\Events\FindEventInstructor;
use App\Http\Controllers\Admin\Events\RemoveEventInstructor;
use App\Http\Controllers\Admin\Events\ShowChooseEventInstructor;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/events/{eventId}/instructors')->middleware(RequireSignIn::ALIAS)->name('admin.events.instructors.')->group(function () use ($id): void {
    Route::match(['GET', 'POST'], '/new', FindEventInstructor::class)->where('eventId', $id)->name('find');
    Route::get('/choose', ShowChooseEventInstructor::class)->where('eventId', $id)->name('choose');
    Route::post('/', AddEventInstructor::class)->where('eventId', $id)->name('add');
    Route::delete('/{personId}', RemoveEventInstructor::class)->where(['eventId' => $id, 'personId' => $id])->name('remove');
});
