<?php

/*
 * Who teaches a session, on the admins' page of it (App\Http\Controllers\Admin\Sessions\ShowSession,
 * docs/design.md EVT-11): adding a person, from the form of a class's choice of its program's instructors or from the
 * page that finds a person for a session with no program, and taking one off. Each is behind the sign-in
 * door, and the API says who may.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Sessions\AddSessionInstructor;
use App\Http\Controllers\Admin\Sessions\FindSessionInstructor;
use App\Http\Controllers\Admin\Sessions\RemoveSessionInstructor;
use App\Http\Controllers\Admin\Sessions\ShowChooseSessionInstructor;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin/sessions/{sessionId}/instructors')->middleware(RequireSignIn::ALIAS)->name('admin.sessions.instructors.')->group(function () use ($id): void {
    Route::match(['GET', 'POST'], '/new', FindSessionInstructor::class)->where('sessionId', $id)->name('find');
    Route::get('/choose', ShowChooseSessionInstructor::class)->where('sessionId', $id)->name('choose');
    Route::post('/', AddSessionInstructor::class)->where('sessionId', $id)->name('add');
    Route::delete('/{personId}', RemoveSessionInstructor::class)->where(['sessionId' => $id, 'personId' => $id])->name('remove');
});
