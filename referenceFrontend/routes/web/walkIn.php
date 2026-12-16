<?php

/*
 * The pages a session walk-in code opens on the person's own phone (docs/design.md EVT-40): the landing at
 * /walk-in, whose query carries the code's id and its secret once, as the instructor's card draws it, which
 * keeps the code and goes on to the session's own page, or says there that the code no longer works. It
 * asks no sign-in.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Sessions\OpenWalkInCode;
use Illuminate\Support\Facades\Route;

Route::prefix('walk-in')->name('walkIn.')->group(function (): void {
    Route::get('/', OpenWalkInCode::class)->name('land');
});
