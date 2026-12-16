<?php

/*
 * The admin screens of violations (docs/design.md VIO-1 to VIO-10, D317): the violation types with the two
 * thresholds, a new type's page and its Create, one type's page, which is its form, its Save and its Delete;
 * the list of violations, one violation's page, which is its form, its Save, Withdraw and Review, each a
 * form's own page that the page opens in a modal, its files added, read and removed; and from a person's
 * page, Record violation, a page that is its form, and Review of their newest counting violation. Every
 * route passes the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Violations\AddViolationFile;
use App\Http\Controllers\Admin\Violations\ChangeViolation;
use App\Http\Controllers\Admin\Violations\ChangeViolationType;
use App\Http\Controllers\Admin\Violations\CreateViolationType;
use App\Http\Controllers\Admin\Violations\DownloadViolationFile;
use App\Http\Controllers\Admin\Violations\ListViolations;
use App\Http\Controllers\Admin\Violations\ListViolationTypes;
use App\Http\Controllers\Admin\Violations\RecordViolation;
use App\Http\Controllers\Admin\Violations\RemoveViolationFile;
use App\Http\Controllers\Admin\Violations\RetireViolationType;
use App\Http\Controllers\Admin\Violations\ReviewViolation;
use App\Http\Controllers\Admin\Violations\SaveThresholds;
use App\Http\Controllers\Admin\Violations\ShowAddViolationFile;
use App\Http\Controllers\Admin\Violations\ShowCreateViolationType;
use App\Http\Controllers\Admin\Violations\ShowRecordViolation;
use App\Http\Controllers\Admin\Violations\ShowReviewNewestViolation;
use App\Http\Controllers\Admin\Violations\ShowReviewViolation;
use App\Http\Controllers\Admin\Violations\ShowThresholds;
use App\Http\Controllers\Admin\Violations\ShowViolation;
use App\Http\Controllers\Admin\Violations\ShowViolationType;
use App\Http\Controllers\Admin\Violations\ShowWithdrawViolation;
use App\Http\Controllers\Admin\Violations\WithdrawViolation;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin/violation-types')->middleware(RequireSignIn::ALIAS)->name('admin.violationTypes.')->group(function () use ($id): void {
    Route::get('/', ListViolationTypes::class)->name('index');
    Route::get('/new', ShowCreateViolationType::class)->name('create');
    Route::post('/', CreateViolationType::class)->name('store');
    Route::get('/thresholds', ShowThresholds::class)->name('thresholds');
    Route::post('/thresholds', SaveThresholds::class)->name('thresholds.save');
    Route::get('/{violationTypeId}', ShowViolationType::class)->where('violationTypeId', $id)->name('show');
    Route::patch('/{violationTypeId}', ChangeViolationType::class)->where('violationTypeId', $id)->name('change');
    Route::delete('/{violationTypeId}', RetireViolationType::class)->where('violationTypeId', $id)->name('retire');
});

Route::prefix('admin/violations')->middleware(RequireSignIn::ALIAS)->name('admin.violations.')->group(function () use ($id): void {
    Route::get('/', ListViolations::class)->name('index');
    Route::get('/{violationId}', ShowViolation::class)->where('violationId', $id)->name('show');
    Route::patch('/{violationId}', ChangeViolation::class)->where('violationId', $id)->name('change');
    Route::get('/{violationId}/withdraw', ShowWithdrawViolation::class)->where('violationId', $id)->name('withdraw');
    Route::post('/{violationId}/withdraw', WithdrawViolation::class)->where('violationId', $id)->name('withdrawn');
    Route::get('/{violationId}/review', ShowReviewViolation::class)->where('violationId', $id)->name('review');
    Route::post('/{violationId}/review', ReviewViolation::class)->where('violationId', $id)->name('reviewed');
    Route::get('/{violationId}/files/new', ShowAddViolationFile::class)->where('violationId', $id)->name('files.new');
    Route::post('/{violationId}/files', AddViolationFile::class)->where('violationId', $id)->name('files.add');
    Route::get('/{violationId}/files/{violationFileId}', DownloadViolationFile::class)->where(['violationId' => $id, 'violationFileId' => $id])->name('files.show');
    Route::delete('/{violationId}/files/{violationFileId}', RemoveViolationFile::class)->where(['violationId' => $id, 'violationFileId' => $id])->name('files.remove');
});

Route::prefix('admin/people/{personId}/violations')->middleware(RequireSignIn::ALIAS)->where(['personId' => Ids::PATTERN])->name('admin.people.violations.')->group(function (): void {
    Route::get('/new', ShowRecordViolation::class)->name('create');
    Route::post('/', RecordViolation::class)->name('store');
    Route::get('/review', ShowReviewNewestViolation::class)->name('review');
});
