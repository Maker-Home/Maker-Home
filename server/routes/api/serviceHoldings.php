<?php

/*
 * The operations of the serviceHoldings tag (docs/design.md SVC-2 to SVC-8, SVC-12): who holds an extra
 * service, taking one and assigning one, ending one, and a unit with its holder and found empty. Loaded
 * under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\ServiceHoldings\AssignService;
use App\Http\Controllers\Api\ServiceHoldings\ConfirmUnitEmpty;
use App\Http\Controllers\Api\ServiceHoldings\EndServiceHolding;
use App\Http\Controllers\Api\ServiceHoldings\ListPersonServiceHoldings;
use App\Http\Controllers\Api\ServiceHoldings\ListServiceHoldings;
use App\Http\Controllers\Api\ServiceHoldings\PreviewServiceTake;
use App\Http\Controllers\Api\ServiceHoldings\ReadServiceHolding;
use App\Http\Controllers\Api\ServiceHoldings\ReadServiceUnit;
use App\Http\Controllers\Api\ServiceHoldings\TakeService;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use Illuminate\Support\Facades\Route;

Route::get('/serviceHoldings', [ListServiceHoldings::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersServiceHoldingList),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference),
]);
Route::post('/serviceHoldings', [AssignService::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersServiceHoldingAssign),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    // A person whose account the caller may not see is unknownReference, as one not on file (R129);
    // notFound is the charger's, for a payer merged away while the charge was on its way.
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::NoUnitFree, RefusalCode::OfferRanOut, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NoSavedMethod, RefusalCode::PluginNotOffered, RefusalCode::InChargeElsewhere, RefusalCode::NotFound),
    KeepIdempotency::class,
    // A repeat sent without a key would assign the service, and charge for it, twice (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(202),
]);
Route::get('/serviceHoldings/{serviceHoldingId}', [ReadServiceHolding::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersServiceHoldingView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::PersonalToken),
]);
Route::put('/serviceHoldings/{serviceHoldingId}/ending', [EndServiceHolding::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersServiceHoldingTake),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A person whose name the caller may not see is answered not found, as an id that names nobody (R129).
Route::get('/people/{personId}/serviceHoldings', [ListPersonServiceHoldings::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersServiceHoldingView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::PersonalToken),
]);
Route::post('/people/{personId}/serviceHoldingPreviews', [PreviewServiceTake::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersServiceHoldingTake),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::NotInGoodStanding, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused),
]);
Route::post('/people/{personId}/serviceHoldings', [TakeService::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersServiceHoldingTake),
    // Its callers are always signed in, so each is counted as the person, never by the address (SEC-7).
    RateLimit::using(RateLimitClass::SignedInMember),
    // Only a caller who is not the holder and does not pay for them is asked a recent reauthentication.
    CheckReauthentication::using(Reauthentication::RecentForOthers),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::NotInGoodStanding, RefusalCode::NoUnitFree, RefusalCode::OfferRanOut, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NoSavedMethod, RefusalCode::PluginNotOffered, RefusalCode::InChargeElsewhere, RefusalCode::NotFound),
    KeepIdempotency::class,
    // A repeat sent without a key would take the service, and charge for it, twice (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(202),
]);
Route::get('/serviceUnits/{serviceUnitId}', [ReadServiceUnit::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersServiceUnitView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/serviceUnits/{serviceUnitId}/releases', [ConfirmUnitEmpty::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersServiceUnitManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnitNotHeld, RefusalCode::HoldingStillRuns),
    KeepIdempotency::class,
    // A repeat sent without a key would be refused, where the first was taken, as a unit held by nobody.
    RequireIdempotencyKey::class,
]);
