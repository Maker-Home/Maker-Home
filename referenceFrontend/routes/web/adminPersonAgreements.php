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
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22}';

Route::prefix('admin/people/{personId}')->middleware(RequireSignIn::ALIAS)->where(['personId' => $id])->name('admin.people.')->group(function () use ($id): void {
    Route::get('/paperSignatures/new', ShowRecordPaperSignature::class)->name('paperSignatures.create');
    Route::post('/paperSignatures', RecordPaperSignature::class)->name('paperSignatures.store');
    Route::get('/agreementSignatures/{agreementSignatureId}/scan/new', ShowAttachScan::class)->where('agreementSignatureId', $id)->name('signatureScan.create');
    Route::put('/agreementSignatures/{agreementSignatureId}/scan', AttachScan::class)->where('agreementSignatureId', $id)->name('signatureScan.set');
    Route::get('/agreementSignatures/{agreementSignatureId}/scan', DownloadScan::class)->where('agreementSignatureId', $id)->name('signatureScan');
});
