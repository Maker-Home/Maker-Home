<?php

/*
 * The PDF of a version of a document given as one (docs/design.md AGR-1, AGR-2, SEC-17), which every page
 * that shows or signs such a version links to (<x-feature::documents.version-body>): served as an attachment that runs
 * nothing, so it opens in the device's own viewer and never as a page of the frontend
 * (App\Http\Controllers\Public\Documents\ShowVersionPdf); and beside it a file as a version held it
 * (CNT-4), which those pages draw where the version's text names it
 * (App\Http\Controllers\Public\Documents\ShowVersionFile). No sign-in door: whoever may read a version
 * reads them, with no credential where it is for everyone, and the call carries the signed-in person's own
 * session where there is one, so a version only some may read, its signer among them, is given only to them.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Documents\ShowVersionFile;
use App\Http\Controllers\Public\Documents\ShowVersionPdf;
use App\Support\Portal\VersionFiles;
use App\Support\Portal\VersionPdf;
use Illuminate\Support\Facades\Route;

Route::get(VersionPdf::ADDRESS, ShowVersionPdf::class)
    ->where(['documentId' => '[A-Za-z0-9]{22,64}', 'versionNumber' => '[1-9][0-9]{0,8}'])
    ->name('documents.versions.pdf');
Route::get(VersionFiles::ADDRESS, ShowVersionFile::class)
    ->where(['documentId' => '[A-Za-z0-9]{22,64}', 'versionNumber' => '[1-9][0-9]{0,8}', 'fileId' => '[A-Za-z0-9]{22,64}'])
    ->name('documents.versions.file');
