<?php

/*
 * A person's agreements on the admin screens (docs/design.md AGR-2, AGR-7): from the Agreements card of
 * the person's page, the form that records an agreement signed on paper with its scan, the form that
 * attaches a scan to such a signature that has none, and the scan downloaded. Every route passes the
 * sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\People\AttachScan;
use App\Http\Controllers\Admin\People\DownloadScan;
use App\Http\Controllers\Admin\People\RecordPaperSignature;
use App\Http\Controllers\Admin\People\ShowAttachScan;
use App\Http\Controllers\Admin\People\ShowRecordPaperSignature;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin/people/{personId}')->middleware(RequireSignIn::ALIAS)->where(['personId' => $id])->name('admin.people.')->group(function () use ($id): void {
    Route::get('/paper-signatures/new', ShowRecordPaperSignature::class)->name('paperSignatures.create');
    Route::post('/paper-signatures', RecordPaperSignature::class)->name('paperSignatures.store');
    Route::get('/agreement-signatures/{agreementSignatureId}/scan/new', ShowAttachScan::class)->where('agreementSignatureId', $id)->name('signatureScan.create');
    Route::put('/agreement-signatures/{agreementSignatureId}/scan', AttachScan::class)->where('agreementSignatureId', $id)->name('signatureScan.set');
    Route::get('/agreement-signatures/{agreementSignatureId}/scan', DownloadScan::class)->where('agreementSignatureId', $id)->name('signatureScan');
});
