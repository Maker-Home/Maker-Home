<?php

/*
 * The admin pages of agreements (docs/design.md AGR-1 to AGR-3, W-18): the list, the form that makes
 * one with its first text, the form that changes one, the form that publishes a new version, and one
 * version shown whole.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Agreements\ListAgreements;
use App\Http\Controllers\Admin\Agreements\PublishAgreementVersion;
use App\Http\Controllers\Admin\Agreements\SaveAgreement;
use App\Http\Controllers\Admin\Agreements\ShowAgreementForm;
use App\Http\Controllers\Admin\Agreements\ShowAgreementVersion;
use App\Http\Controllers\Admin\Agreements\ShowPublishAgreementVersion;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$key = '[a-z][A-Za-z0-9]{0,39}';

Route::prefix('admin/agreements')->middleware(RequireSignIn::ALIAS)->name('admin.agreements.')->group(function () use ($key): void {
    Route::get('/', ListAgreements::class)->name('index');
    Route::get('/new', ShowAgreementForm::class)->name('new');
    Route::post('/', SaveAgreement::class)->name('add');
    Route::get('/{agreementKey}/change', ShowAgreementForm::class)->where('agreementKey', $key)->name('edit');
    Route::patch('/{agreementKey}', SaveAgreement::class)->where('agreementKey', $key)->name('change');
    Route::get('/{agreementKey}/versions/new', ShowPublishAgreementVersion::class)->where('agreementKey', $key)->name('newVersion');
    Route::post('/{agreementKey}/versions', PublishAgreementVersion::class)->where('agreementKey', $key)->name('publish');
    Route::get('/{agreementKey}/versions/{versionNumber}', ShowAgreementVersion::class)->where(['agreementKey' => $key, 'versionNumber' => '[1-9][0-9]{0,8}'])->name('version');
});
