<?php

/*
 * The PDF of a version of a document given as one (docs/design.md AGR-1, AGR-2, SEC-17), which every page
 * that shows or signs such a version links to (<x-version-body>): served as an attachment that runs
 * nothing, so it opens in the device's own viewer and never as a page of the frontend
 * (App\Http\Controllers\Public\Documents\ShowVersionPdf). No sign-in door: anyone reads every version of
 * an agreement, and the call carries the signed-in person's own session where there is one, so a version
 * only some may read is given only to them.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Documents\ShowVersionPdf;
use App\Support\Portal\VersionPdf;
use Illuminate\Support\Facades\Route;

Route::get(VersionPdf::ADDRESS, ShowVersionPdf::class)
    ->where(['documentId' => '[A-Za-z0-9]{22,64}', 'versionNumber' => '[1-9][0-9]{0,8}'])
    ->name('documents.versions.pdf');
