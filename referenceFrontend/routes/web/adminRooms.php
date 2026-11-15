<?php

/*
 * The admin screens for the rooms events are held in (docs/design.md EVT-25): the rooms listed, one made,
 * renamed and retired. Each form is a page of its own that the list opens in a modal.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Rooms\CreateRoom;
use App\Http\Controllers\Admin\Rooms\ListRooms;
use App\Http\Controllers\Admin\Rooms\RenameRoom;
use App\Http\Controllers\Admin\Rooms\RetireRoom;
use App\Http\Controllers\Admin\Rooms\ShowCreateRoom;
use App\Http\Controllers\Admin\Rooms\ShowRenameRoom;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function (): void {
    Route::get('/rooms', ListRooms::class)->name('rooms.index');
    Route::get('/rooms/new', ShowCreateRoom::class)->name('rooms.create');
    Route::post('/rooms', CreateRoom::class)->name('rooms.store');
    Route::get('/rooms/{roomId}/rename', ShowRenameRoom::class)->name('rooms.rename');
    Route::patch('/rooms/{roomId}', RenameRoom::class)->name('rooms.change');
    Route::delete('/rooms/{roomId}', RetireRoom::class)->name('rooms.retire');
});
