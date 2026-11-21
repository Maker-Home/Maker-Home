<?php

/*
 * The admin screens of certifications (docs/design.md CERT-1, CERT-2, CERT-4, CERT-9): the list, the
 * form that defines or edits one, one certification's page and deleting it; the form of what it carries,
 * the step that shows what a change of it would do, and its save (PRM-3, PRM-7); the documents it carries
 * chosen, and a new one written for it (CNT-7); Grant from its page, which
 * searches the roll; the form on a person's page that grants one by hand, and revoking a holding with the
 * reason; and Add and Remove on the Requires card of a tool's and an area's page, each route of those
 * saying which by its default `type`, as the pages of tools and areas do. Every route passes the sign-in
 * door.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Certifications\AddRequirement;
use App\Http\Controllers\Admin\Certifications\ChangeCertificationDocuments;
use App\Http\Controllers\Admin\Certifications\CreateCertificationDocument;
use App\Http\Controllers\Admin\Certifications\DeleteCertification;
use App\Http\Controllers\Admin\Certifications\FindCertificationHolder;
use App\Http\Controllers\Admin\Certifications\GrantCertification;
use App\Http\Controllers\Admin\Certifications\ListCertifications;
use App\Http\Controllers\Admin\Certifications\RemoveRequirement;
use App\Http\Controllers\Admin\Certifications\ReviewCertificationPermissions;
use App\Http\Controllers\Admin\Certifications\RevokeCertification;
use App\Http\Controllers\Admin\Certifications\SaveCertification;
use App\Http\Controllers\Admin\Certifications\SaveCertificationPermissions;
use App\Http\Controllers\Admin\Certifications\ShowAddRequirement;
use App\Http\Controllers\Admin\Certifications\ShowCertification;
use App\Http\Controllers\Admin\Certifications\ShowCertificationDocuments;
use App\Http\Controllers\Admin\Certifications\ShowCertificationForm;
use App\Http\Controllers\Admin\Certifications\ShowCertificationPermissions;
use App\Http\Controllers\Admin\Certifications\ShowCreateCertificationDocument;
use App\Http\Controllers\Admin\Certifications\ShowGrantCertification;
use App\Http\Controllers\Admin\Certifications\ShowRevokeCertification;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/certifications')->middleware(RequireSignIn::ALIAS)->name('admin.certifications.')->group(function () use ($id): void {
    Route::get('/', ListCertifications::class)->name('index');
    Route::get('/new', ShowCertificationForm::class)->name('new');
    Route::post('/', SaveCertification::class)->name('add');
    Route::get('/{certificationId}', ShowCertification::class)->where('certificationId', $id)->name('show');
    Route::get('/{certificationId}/edit', ShowCertificationForm::class)->where('certificationId', $id)->name('edit');
    Route::patch('/{certificationId}', SaveCertification::class)->where('certificationId', $id)->name('change');
    Route::delete('/{certificationId}', DeleteCertification::class)->where('certificationId', $id)->name('delete');
    Route::get('/{certificationId}/holders/new', FindCertificationHolder::class)->where('certificationId', $id)->name('holders.find');
    Route::get('/{certificationId}/permissions', ShowCertificationPermissions::class)->where('certificationId', $id)->name('permissions');
    Route::post('/{certificationId}/permissions/review', ReviewCertificationPermissions::class)->where('certificationId', $id)->name('permissions.review');
    Route::put('/{certificationId}/permissions', SaveCertificationPermissions::class)->where('certificationId', $id)->name('permissions.save');
    Route::get('/{certificationId}/documents', ShowCertificationDocuments::class)->where('certificationId', $id)->name('documents');
    Route::put('/{certificationId}/documents', ChangeCertificationDocuments::class)->where('certificationId', $id)->name('documents.change');
    Route::get('/{certificationId}/documents/new', ShowCreateCertificationDocument::class)->where('certificationId', $id)->name('documents.create');
    Route::post('/{certificationId}/documents', CreateCertificationDocument::class)->where('certificationId', $id)->name('documents.store');
});

Route::prefix('admin/people/{personId}/certifications')->middleware(RequireSignIn::ALIAS)->where(['personId' => $id])->name('admin.people.certifications.')->group(function (): void {
    Route::get('/new', ShowGrantCertification::class)->name('create');
    Route::post('/', GrantCertification::class)->name('store');
});

Route::prefix('admin/certificationHoldings/{certificationHoldingId}')->middleware(RequireSignIn::ALIAS)->where(['certificationHoldingId' => $id])->name('admin.certificationHoldings.')->group(function (): void {
    Route::get('/revoke', ShowRevokeCertification::class)->name('revoke');
    Route::put('/revocation', RevokeCertification::class)->name('revocation');
});

foreach (['tool' => 'tools', 'area' => 'areas'] as $type => $plural) {
    Route::prefix('admin/'.$plural.'/{placeId}/requirements')->middleware(RequireSignIn::ALIAS)->where(['placeId' => $id])->name('admin.'.$plural.'.requirements.')->group(function () use ($id, $type): void {
        Route::get('/new', ShowAddRequirement::class)->defaults('type', $type)->name('new');
        Route::post('/', AddRequirement::class)->defaults('type', $type)->name('add');
        Route::delete('/{certificationId}', RemoveRequirement::class)->defaults('type', $type)->where('certificationId', $id)->name('remove');
    });
}
