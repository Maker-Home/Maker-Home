<?php

/*
 * Edit the program, on the member's side: the page where a person on a program's list of instructors
 * changes its description and its picture (App\Http\Controllers\Portal\Teaching\ShowProgramText), opened
 * from a class's card and from Classes you teach on the Teaching page, and the press that saves it
 * (App\Http\Controllers\Portal\Teaching\ChangeProgramText), which lands where the page was opened from.
 * Both pass the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Teaching\ChangeProgramText;
use App\Http\Controllers\Portal\Teaching\ShowProgramText;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$programId = Ids::PATTERN;

Route::get('/portal/teaching/programs/{programId}/text', ShowProgramText::class)->where('programId', $programId)
    ->middleware(RequireSignIn::ALIAS)->name('portal.teaching.programs.text');

Route::patch('/portal/teaching/programs/{programId}/text', ChangeProgramText::class)->where('programId', $programId)
    ->middleware(RequireSignIn::ALIAS)->name('portal.teaching.programs.text.change');
