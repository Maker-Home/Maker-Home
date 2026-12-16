<?php

/*
 * Who is registered for a session, on the admins' page of it (App\Http\Controllers\Admin\Sessions\ShowSession):
 * finding a person to register, the form that registers them, which opens in a modal, canceling a
 * registration and sending it a new session pass; and letting a hold of seats go. Each is behind the sign-in door, and the API says who may.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Sessions\AddRegistration;
use App\Http\Controllers\Admin\Sessions\CancelRegistrant;
use App\Http\Controllers\Admin\Sessions\FindRegistrant;
use App\Http\Controllers\Admin\Sessions\LetHoldGo;
use App\Http\Controllers\Admin\Sessions\ReissueRegistrantPass;
use App\Http\Controllers\Admin\Sessions\ShowAddRegistration;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin/sessions/{sessionId}/registrations')->middleware(RequireSignIn::ALIAS)->name('admin.sessions.registrations.')->group(function () use ($id): void {
    Route::match(['GET', 'POST'], '/people', FindRegistrant::class)->where('sessionId', $id)->name('people');
    Route::get('/new/{personId}', ShowAddRegistration::class)->where(['sessionId' => $id, 'personId' => $id])->name('new');
    Route::post('/{personId}', AddRegistration::class)->where(['sessionId' => $id, 'personId' => $id])->name('add');
    Route::post('/{registrationId}/cancellation', CancelRegistrant::class)->where(['sessionId' => $id, 'registrationId' => $id])->name('cancel');
    Route::post('/{registrationId}/passes', ReissueRegistrantPass::class)->where(['sessionId' => $id, 'registrationId' => $id])->name('reissuePass');
});
Route::post('admin/sessions/{sessionId}/holds/{purchaseId}/cancellation', LetHoldGo::class)->middleware(RequireSignIn::ALIAS)
    ->where(['sessionId' => $id, 'purchaseId' => $id])->name('admin.sessions.holds.cancel');
