<?php

/*
 * A person's ID checks on the admin screens (docs/design.md MEM-13, MEM-18): from the ID check card of the
 * person's page, the form that records a check, with the legal name as the ID shows it, and the check
 * sent. Every route passes the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\People\RecordIdentityCheck;
use App\Http\Controllers\Admin\People\ShowRecordIdentityCheck;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/people/{personId}')->middleware(RequireSignIn::ALIAS)->where(['personId' => Ids::PATTERN])->name('admin.people.')->group(function (): void {
    Route::get('/identity-checks/new', ShowRecordIdentityCheck::class)->name('identityChecks.create');
    Route::post('/identity-checks', RecordIdentityCheck::class)->name('identityChecks.store');
});
