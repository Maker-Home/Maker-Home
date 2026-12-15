<?php

/*
 * The operations of the event purchases tag (docs/design.md EVT-3, EVT-4): seats at an event bought as a
 * purchase, the purchases of an event listed, and one canceled. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\SessionPurchases\CancelSessionPurchase;
use App\Http\Controllers\Api\SessionPurchases\ListSessionPurchases;
use App\Http\Controllers\Api\SessionPurchases\StartSessionPurchase;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

// The holds of seats at an event, which an admin sees and lets go (SEC-13). A purchase names nobody.
Route::get('/sessions/{sessionId}/purchases', [ListSessionPurchases::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'sessionPurchase'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A purchase of another event's is not found, as an id that names nothing.
Route::delete('/sessions/{sessionId}/purchases/{purchaseId}', [CancelSessionPurchase::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'sessionPurchase'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::PaymentUnderWay),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
// Public: a caller nobody signed in buys seats, and a member pays with a card not saved (R524). The email
// typed is counted by the operation under the count every message to a typed address shares (SEC-14),
// since a signed-in caller types none.
Route::post('/sessions/{sessionId}/purchases', [StartSessionPurchase::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('events.session.view', 'events.registration.mine.create'),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::NotFound, RefusalCode::PermissionMissing, RefusalCode::UnknownReference, RefusalCode::OverLimit, RefusalCode::RegistrationNotHere, RefusalCode::SessionCanceled, RefusalCode::SessionEnded, RefusalCode::RegistrationClosed, RefusalCode::RegistrationBlocked, RefusalCode::NotInGoodStanding, RefusalCode::EmailRefused, RefusalCode::AudienceExcludes, RefusalCode::AgeLineExcludes, RefusalCode::GuardianNeeded, RefusalCode::CertificationRequired, RefusalCode::GuestsNotAllowed, RefusalCode::AlreadyRegistered, RefusalCode::SessionFull, RefusalCode::PricingLevelSoldOut, RefusalCode::PaymentUnderWay, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::WalkInCodeRefused),
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
