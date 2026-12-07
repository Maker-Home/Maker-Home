<?php

/*
 * Who is registered for an event, on the admins' page of it (App\Http\Controllers\Admin\Events\ShowEvent):
 * finding a person to register, the form that registers them, which opens in a modal, canceling a
 * registration and sending it a new class pass; and letting a hold of seats go. Each is behind the sign-in door, and the API says who may.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Events\AddRegistration;
use App\Http\Controllers\Admin\Events\CancelRegistrant;
use App\Http\Controllers\Admin\Events\FindRegistrant;
use App\Http\Controllers\Admin\Events\LetHoldGo;
use App\Http\Controllers\Admin\Events\ReissueRegistrantPass;
use App\Http\Controllers\Admin\Events\ShowAddRegistration;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/events/{eventId}/registrations')->middleware(RequireSignIn::ALIAS)->name('admin.events.registrations.')->group(function () use ($id): void {
    Route::match(['GET', 'POST'], '/people', FindRegistrant::class)->where('eventId', $id)->name('people');
    Route::get('/new/{personId}', ShowAddRegistration::class)->where(['eventId' => $id, 'personId' => $id])->name('new');
    Route::post('/{personId}', AddRegistration::class)->where(['eventId' => $id, 'personId' => $id])->name('add');
    Route::post('/{eventRegistrationId}/cancellation', CancelRegistrant::class)->where(['eventId' => $id, 'eventRegistrationId' => $id])->name('cancel');
    Route::post('/{eventRegistrationId}/passes', ReissueRegistrantPass::class)->where(['eventId' => $id, 'eventRegistrationId' => $id])->name('reissuePass');
});
Route::post('admin/events/{eventId}/holds/{purchaseId}/cancellation', LetHoldGo::class)->middleware(RequireSignIn::ALIAS)
    ->where(['eventId' => $id, 'purchaseId' => $id])->name('admin.events.holds.cancel');
