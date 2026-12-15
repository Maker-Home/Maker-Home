<?php

/*
 * The visitor's Classes page (App\Http\Controllers\Public\Classes\ShowClasses), open to anyone, in the
 * public layout: every program the organization teaches, grouped by category, with the programs looking for an
 * instructor at the end; and a program's own page (App\Http\Controllers\Public\Classes\ShowPublicProgram),
 * which the Classes page opens over itself, with the own page of each picture of its gallery Pictures from classes. A person signed in is sent on to their own Classes page, and to
 * the member's page of a program (routes/web/portalClasses.php). A program's picture for anyone is served at
 * its public address (routes/web/publicPictures.php).
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Classes\ShowClasses;
use App\Http\Controllers\Public\Classes\ShowPublicProgram;
use App\Http\Controllers\Public\Classes\ShowPublicProgramPicture;
use Illuminate\Support\Facades\Route;

Route::get('/classes', ShowClasses::class)->name('public.classes');
Route::get('/classes/{programId}', ShowPublicProgram::class)->where('programId', '[A-Za-z0-9]{22,64}')->name('public.classes.program');
Route::get('/classes/{programId}/pictures/{sessionReviewPictureId}', ShowPublicProgramPicture::class)->where(['programId' => '[A-Za-z0-9]{22,64}', 'sessionReviewPictureId' => '[A-Za-z0-9]{22,64}'])->name('public.classes.picture');
