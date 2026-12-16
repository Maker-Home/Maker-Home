<?php

/*
 * The step after the first factor, on the frontend's own pages (docs/design.md SEC-2, SEC-59, D199): a
 * sign-in whose password was right, or a link that was pressed, waits here for a code from an
 * authenticator app, a recovery code or a passkey. `step` names which, `signIn` or `link`. Neither page
 * is behind the sign-in door: nobody is signed in yet, and the server says whether a step waits.
 */

declare(strict_types=1);

use App\Http\Controllers\SignIn\SecondFactor\AnswerSecondFactorStep;
use App\Http\Controllers\SignIn\SecondFactor\ShowSecondFactorStep;
use Illuminate\Support\Facades\Route;

Route::get('/sign-in/second-factor', ShowSecondFactorStep::class)->name('signIn.secondFactor');
Route::post('/sign-in/second-factor', AnswerSecondFactorStep::class)->name('signIn.secondFactor.answer');
