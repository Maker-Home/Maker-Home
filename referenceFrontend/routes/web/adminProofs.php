<?php

/*
 * The admin screens for proofs for a lower price (docs/design.md MEM-23): the types of proof listed, one
 * made, renamed and retired; and from the Proofs card of a person's page, the form that records a proof and
 * the one that ends a proof early. Each form is a page of its own that its list or card opens in a modal.
 * Every route passes the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Proofs\CreateProofType;
use App\Http\Controllers\Admin\Proofs\EndProof;
use App\Http\Controllers\Admin\Proofs\ListProofTypes;
use App\Http\Controllers\Admin\Proofs\RecordProof;
use App\Http\Controllers\Admin\Proofs\RenameProofType;
use App\Http\Controllers\Admin\Proofs\RetireProofType;
use App\Http\Controllers\Admin\Proofs\ShowCreateProofType;
use App\Http\Controllers\Admin\Proofs\ShowEndProof;
use App\Http\Controllers\Admin\Proofs\ShowRecordProof;
use App\Http\Controllers\Admin\Proofs\ShowRenameProofType;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function (): void {
    Route::get('/proofTypes', ListProofTypes::class)->name('proofTypes.index');
    Route::get('/proofTypes/new', ShowCreateProofType::class)->name('proofTypes.create');
    Route::post('/proofTypes', CreateProofType::class)->name('proofTypes.store');
    Route::get('/proofTypes/{proofTypeId}/rename', ShowRenameProofType::class)->name('proofTypes.rename');
    Route::patch('/proofTypes/{proofTypeId}', RenameProofType::class)->name('proofTypes.change');
    Route::delete('/proofTypes/{proofTypeId}', RetireProofType::class)->name('proofTypes.retire');
});

Route::prefix('admin/people/{personId}')->middleware(RequireSignIn::ALIAS)->where(['personId' => '[A-Za-z0-9]{22}'])->name('admin.people.')->group(function (): void {
    Route::get('/proofs/new', ShowRecordProof::class)->name('proofs.create');
    Route::post('/proofs', RecordProof::class)->name('proofs.store');
    Route::get('/proofs/{proofId}/end', ShowEndProof::class)->where(['proofId' => '[A-Za-z0-9]{22}'])->name('proofs.end');
    Route::post('/proofs/{proofId}/end', EndProof::class)->where(['proofId' => '[A-Za-z0-9]{22}'])->name('proofs.ended');
});
