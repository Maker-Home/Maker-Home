<?php

/*
 * What a registration for an event lets its holder into, on the admins' page of it
 * (App\Http\Controllers\Admin\Events\ShowEvent, docs/design.md EVT-34): the form its Access card opens in a
 * modal, and its save. Behind the sign-in door, and the API says who may.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Events\SetEventAccess;
use App\Http\Controllers\Admin\Events\ShowEventAccess;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/events/{eventId}/access')->middleware(RequireSignIn::ALIAS)->name('admin.events.')->group(function () use ($id): void {
    Route::get('/', ShowEventAccess::class)->where('eventId', $id)->name('access');
    Route::put('/', SetEventAccess::class)->where('eventId', $id)->name('setAccess');
});
