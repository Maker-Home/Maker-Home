<?php

/*
 * The Classes page (App\Http\Controllers\Public\Classes\ShowClasses), open to anyone, in the public layout:
 * every program the organization teaches, grouped by category, with the programs looking for an instructor
 * at the end; a person signed in is sent on to their own Classes page (routes/web/portalClasses.php). A
 * program's one page (App\Http\Controllers\Public\Classes\ShowProgram), its id then the words of its name
 * (docs/design.md POR-24), drawn for a visitor in the public layout and for a person signed in in the
 * member's, with the own page of each picture of its gallery Pictures from classes under `gallery`. A
 * program's picture for anyone is served at its public address, `/programs/{programId}/pictures/{pictureId}`
 * (routes/web/publicPictures.php), which is why the gallery's pages stand under a word of their own.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Classes\ShowClasses;
use App\Http\Controllers\Public\Classes\ShowProgram;
use App\Http\Controllers\Public\Classes\ShowProgramPicture;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

Route::get('/classes', ShowClasses::class)->name('public.classes');
Route::get('/programs/{programId}/gallery/{sessionReviewPictureId}', ShowProgramPicture::class)->where(['programId' => Ids::PATTERN, 'sessionReviewPictureId' => Ids::PATTERN])->name('public.classes.picture');
Route::get('/programs/{programId}/{words?}', ShowProgram::class)->where('programId', Ids::PATTERN)->name('public.classes.program');
