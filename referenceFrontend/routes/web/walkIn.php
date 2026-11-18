<?php

/*
 * The pages an event walk-in code opens on the person's own phone (docs/design.md EVT-40): the landing at
 * /walkIn, whose query carries the code's id and its secret once, as the instructor's card draws it, which
 * keeps the code and goes on to the event's own page; and the page that says a code no longer works,
 * which calls nothing. Neither asks a sign-in.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Events\OpenWalkInCode;
use App\Http\Controllers\Public\Events\ShowWalkInNotWorking;
use Illuminate\Support\Facades\Route;

Route::prefix('walkIn')->name('walkIn.')->group(function (): void {
    Route::get('/', OpenWalkInCode::class)->name('land');
    Route::get('/notWorking', ShowWalkInNotWorking::class)->name('notWorking');
});
