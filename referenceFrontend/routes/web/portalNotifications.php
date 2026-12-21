<?php

/*
 * How a member is told (docs/design.md NTF-3, POR-9, MSG-9, D94): the Notifications page, with the notices
 * in their groups and the channels each goes on, the press that sets a group at once, the form that changes
 * one, and the consent to texts, given on a form of its own after the phone number is confirmed by a code
 * texted to it, and withdrawn from the page. Every route passes the sign-in door.
 * App\Providers\PortalNotificationsServiceProvider adds the page to the account menu.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Notifications\AnswerPhoneConfirmation;
use App\Http\Controllers\Portal\Notifications\BeginPhoneConfirmation;
use App\Http\Controllers\Portal\Notifications\ChangeNotification;
use App\Http\Controllers\Portal\Notifications\ChangeNotificationGroup;
use App\Http\Controllers\Portal\Notifications\GiveTextConsent;
use App\Http\Controllers\Portal\Notifications\ShowNotificationForm;
use App\Http\Controllers\Portal\Notifications\ShowNotifications;
use App\Http\Controllers\Portal\Notifications\ShowTextConsentForm;
use App\Http\Controllers\Portal\Notifications\WithdrawTextConsent;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$key = ['notificationKey' => '[A-Za-z0-9]+(\.[A-Za-z0-9]+)*'];

Route::prefix('portal/notifications')->middleware(RequireSignIn::ALIAS)->name('portal.notifications')->group(function () use ($key): void {
    Route::get('/', ShowNotifications::class);
    Route::get('/texts', ShowTextConsentForm::class)->name('.texts');
    Route::put('/texts', GiveTextConsent::class)->name('.texts.give');
    Route::delete('/texts', WithdrawTextConsent::class)->name('.texts.withdraw');
    Route::post('/texts/confirmations', BeginPhoneConfirmation::class)->name('.texts.confirm');
    Route::post('/texts/confirmations/answers', AnswerPhoneConfirmation::class)->name('.texts.answer');
    Route::put('/groups/{group}', ChangeNotificationGroup::class)->where('group', 'billing|membershipAndAccount|classesAndEvents|teaching|security')->name('.groups.change');
    Route::get('/{notificationKey}/edit', ShowNotificationForm::class)->where($key)->name('.edit');
    Route::put('/{notificationKey}', ChangeNotification::class)->where($key)->name('.change');
});
