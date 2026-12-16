<?php

/*
 * The admin screens for programs (docs/design.md EVT-1, EVT-5, AGE-4): the programs listed; a program made,
 * read, changed and retired; its lines for the age bands saved together; and its instructors added, found,
 * marked active or not and taken off; and the documents it carries chosen. A new program's page is the
 * program's page empty, which the list's New program leads to; a program's page is its form, and has no Edit.
 * App\Providers\ProgramsAdminServiceProvider adds the menu entry. Each page opens only for a person whose
 * role reads every program, since the API also answers a program to the people who can come to it.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Programs\AddProgramInstructor;
use App\Http\Controllers\Admin\Programs\ChangeProgram;
use App\Http\Controllers\Admin\Programs\ChangeProgramInstructor;
use App\Http\Controllers\Admin\Programs\CreateProgram;
use App\Http\Controllers\Admin\Programs\FindProgramInstructor;
use App\Http\Controllers\Admin\Programs\ListPrograms;
use App\Http\Controllers\Admin\Programs\RemoveProgramInstructor;
use App\Http\Controllers\Admin\Programs\RetireProgram;
use App\Http\Controllers\Admin\Programs\ShowCreateProgram;
use App\Http\Controllers\Admin\Programs\ShowProgram;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin/programs')->middleware(RequireSignIn::ALIAS)->name('admin.programs.')->group(function () use ($id): void {
    Route::get('/', ListPrograms::class)->name('index');
    Route::get('/new', ShowCreateProgram::class)->name('create');
    Route::post('/', CreateProgram::class)->name('store');
    Route::get('/{programId}', ShowProgram::class)->where('programId', $id)->name('show');
    Route::patch('/{programId}', ChangeProgram::class)->where('programId', $id)->name('change');
    Route::delete('/{programId}', RetireProgram::class)->where('programId', $id)->name('retire');
    Route::match(['GET', 'POST'], '/{programId}/instructors/new', FindProgramInstructor::class)->where('programId', $id)->name('instructors.find');
    Route::put('/{programId}/instructors/{personId}', AddProgramInstructor::class)->where(['programId' => $id, 'personId' => $id])->name('instructors.add');
    Route::patch('/{programId}/instructors/{personId}', ChangeProgramInstructor::class)->where(['programId' => $id, 'personId' => $id])->name('instructors.change');
    Route::delete('/{programId}/instructors/{personId}', RemoveProgramInstructor::class)->where(['programId' => $id, 'personId' => $id])->name('instructors.remove');
});
