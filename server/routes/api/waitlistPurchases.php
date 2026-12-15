<?php

/*
 * The operations of the waitlist purchases tag (docs/design.md EVT-6, EVT-31): a seat offered from an event's
 * waitlist taken, as a purchase. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\WaitlistPurchases\AcceptWaitlistOffer;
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

Route::post('/sessionWaitlistEntries/{sessionWaitlistEntryId}/purchases', [AcceptWaitlistOffer::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'waitlistPurchase', alsoFor: [Relationship::Own, Relationship::ScopeSubject]), AlsoAsks::using('events.registration.mine.create'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::WaitlistEntryLink),
    DeclareRefusals::using(RefusalCode::OfferRanOut, RefusalCode::UnknownReference, RefusalCode::OverLimit, RefusalCode::RegistrationNotHere, RefusalCode::SessionCanceled, RefusalCode::SessionEnded, RefusalCode::RegistrationClosed, RefusalCode::RegistrationBlocked, RefusalCode::NotInGoodStanding, RefusalCode::EmailRefused, RefusalCode::AudienceExcludes, RefusalCode::AgeLineExcludes, RefusalCode::GuardianNeeded, RefusalCode::CertificationRequired, RefusalCode::GuestsNotAllowed, RefusalCode::AlreadyRegistered, RefusalCode::SessionFull, RefusalCode::PricingLevelSoldOut, RefusalCode::PaymentUnderWay, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused),
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
