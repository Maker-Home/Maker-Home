<?php

/*
 * The operations of the recovery tag (docs/design.md PAY-21 to PAY-26, PAY-35, PAY-49, SEC-32): a case of a
 * failed payment, read by its payer or through the link its messages carry, and closed by an admin; the
 * cases across people, and what admins do to follow one through: its notes and logged contacts, its
 * messages, a hold and a reminder; the cases a person pays for; and the requests that people save a payment method while nothing is owed, listed,
 * made and sent again, with the checkout their link starts. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Recovery\AddRecoveryCaseNote;
use App\Http\Controllers\Api\Recovery\CloseRecoveryCase;
use App\Http\Controllers\Api\Recovery\HoldRecoveryCase;
use App\Http\Controllers\Api\Recovery\ListMethodRequests;
use App\Http\Controllers\Api\Recovery\ListPersonRecoveryCases;
use App\Http\Controllers\Api\Recovery\ListRecoveryCaseMessages;
use App\Http\Controllers\Api\Recovery\ListRecoveryCaseNotes;
use App\Http\Controllers\Api\Recovery\ListRecoveryCases;
use App\Http\Controllers\Api\Recovery\ReadRecoveryCase;
use App\Http\Controllers\Api\Recovery\ReleaseRecoveryCase;
use App\Http\Controllers\Api\Recovery\SendMethodRequestReminder;
use App\Http\Controllers\Api\Recovery\SendRecoveryCaseReminder;
use App\Http\Controllers\Api\Recovery\StartMethodRequestCheckout;
use App\Http\Controllers\Api\Recovery\StartMethodRequests;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use Illuminate\Support\Facades\Route;

Route::get('/recoveryCases/{recoveryCaseId}', [ReadRecoveryCase::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyRecoveryView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    // The page a case's link opens reads the case with the link's token, held to that case (SEC-32).
    CheckScope::using(TokenScope::Everything, TokenScope::PersonalToken, TokenScope::PayLink),
]);
// Closing names the admin who closes it, and moves no money; a case closed already answers as it stands.
Route::put('/recoveryCases/{recoveryCaseId}/closure', [CloseRecoveryCase::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyRecoveryWork),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CaseNotOpen),
]);
// Every case names its payer whole with their money, so the list is refused to a caller who may not see everyone's (R129).
Route::get('/recoveryCases', [ListRecoveryCases::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyRecoveryList),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/recoveryCases/{recoveryCaseId}/notes', [ListRecoveryCaseNotes::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MoneyRecoveryList),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A note names the admin who writes it; a second press under the same key writes one note.
Route::post('/recoveryCases/{recoveryCaseId}/notes', [AddRecoveryCaseNote::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyRecoveryWork),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    KeepIdempotency::class,
    AnswerStatus::using(201),
]);
Route::get('/recoveryCases/{recoveryCaseId}/messages', [ListRecoveryCaseMessages::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MoneyRecoveryList),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A hold names the admin who sets it, and is set again whole; a release starts the case's messages again.
Route::put('/recoveryCases/{recoveryCaseId}/hold', [HoldRecoveryCase::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyRecoveryWork),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CaseNotOpen),
]);
Route::delete('/recoveryCases/{recoveryCaseId}/hold', [ReleaseRecoveryCase::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyRecoveryWork),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CaseNotOpen),
]);
Route::post('/recoveryCases/{recoveryCaseId}/reminders', [SendRecoveryCaseReminder::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyRecoveryWork),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CaseNotOpen),
    KeepIdempotency::class,
    // A repeat sent without a key would send the message again.
    RequireIdempotencyKey::class,
    AnswerStatus::using(202),
]);
// A person whose name and money the caller may not see is answered not found, as an id that names nobody (R129).
Route::get('/people/{personId}/recoveryCases', [ListPersonRecoveryCases::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MoneyRecoveryView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::PersonalToken),
]);
Route::get('/methodRequests', [ListMethodRequests::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyRecoveryList),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/methodRequests', [StartMethodRequests::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyRecoveryManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    KeepIdempotency::class,
    // A repeat sent without a key would ask the same people again, under a new request each.
    RequireIdempotencyKey::class,
    AnswerStatus::using(202),
]);
// The press on the page a request's link opens: the link's token alone reaches it, for its own request (SEC-32).
Route::post('/methodRequests/current/checkouts', [StartMethodRequestCheckout::class, '__invoke'])->middleware([
    CheckPermission::ownRecords(Permission::MoneyPaymentMethodChange),
    RateLimit::using(RateLimitClass::Checkout),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::SaveMethodLink),
    DeclareRefusals::using(RefusalCode::NotFound, RefusalCode::MethodAlreadySaved, RefusalCode::ReturnAddressRefused, RefusalCode::ChallengeNeeded, RefusalCode::CheckoutPaused, RefusalCode::OverLimit, RefusalCode::PluginNotOffered, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would begin a second saving (API-4).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
]);
Route::post('/methodRequests/{methodRequestId}/reminders', [SendMethodRequestReminder::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyRecoveryManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    KeepIdempotency::class,
    // A repeat sent without a key would send the message again.
    RequireIdempotencyKey::class,
    AnswerStatus::using(202),
]);
