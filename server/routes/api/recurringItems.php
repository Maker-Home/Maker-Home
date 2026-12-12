<?php

/*
 * The operations of the recurringItems tag (docs/design.md SVC-2 to SVC-8, SVC-11, SVC-12): who holds an
 * extra item and a holding's place in that list, taking one and assigning one, ending one and renewing one,
 * and a unit with its holder. Loaded
 * under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\RecurringItems\AssignItem;
use App\Http\Controllers\Api\RecurringItems\EndRecurringItem;
use App\Http\Controllers\Api\RecurringItems\ListPersonRecurringItems;
use App\Http\Controllers\Api\RecurringItems\ListRecurringItemMessages;
use App\Http\Controllers\Api\RecurringItems\ListRecurringItems;
use App\Http\Controllers\Api\RecurringItems\PreviewItemAssignment;
use App\Http\Controllers\Api\RecurringItems\PreviewItemTake;
use App\Http\Controllers\Api\RecurringItems\ReadRecurringItem;
use App\Http\Controllers\Api\RecurringItems\ReadRecurringItemNeighbors;
use App\Http\Controllers\Api\RecurringItems\RenewRecurringItem;
use App\Http\Controllers\Api\RecurringItems\TakeItem;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use App\Services\Items\RecurringItemResources;
use Illuminate\Support\Facades\Route;

Route::get('/recurringItems', [ListRecurringItems::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/recurringItems', [AssignItem::class, '__invoke'])->middleware([
    CheckPermission::byPath(), AlsoAsks::using('money.invoiceAdjustment.create', 'money.invoice.pay'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    // A person whose account the caller may not see is unknownReference, as one not on file (R129);
    // notFound is the charger's, for a payer merged away while the charge was on its way.
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::NoUnitFree, RefusalCode::OfferRanOut, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NoSavedMethod, RefusalCode::PluginNotOffered, RefusalCode::InChargeElsewhere, RefusalCode::PaymentUnderWay, RefusalCode::NotFound, RefusalCode::Unavailable, RefusalCode::PriceChanged),
    KeepIdempotency::class,
    // A repeat sent without a key would assign the item, and charge for it, twice (PAY-16).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(202),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// What assigning would charge (SVC-2, PAY-16): asked as the assignment asks, by its own path, and writes nothing.
Route::post('/recurringItems/preview', [PreviewItemAssignment::class, '__invoke'])->middleware([
    CheckPermission::preview('assignItem'), AlsoAsks::using('money.invoiceAdjustment.create', 'money.invoice.pay'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::get('/recurringItems/{recurringItemId}', [ReadRecurringItem::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// The messages sent to the holder about a holding (SVC-15), read by whoever may read the holding, as its read is.
Route::get('/recurringItems/{recurringItemId}/messages', [ListRecurringItemMessages::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'recurringItem', alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A holding's place in the list of holdings, read as the list is, under its permission, and only by a caller who
// sees the account and the name of every holder; a holding whose holder the caller may not be given is refused as
// an id that names nothing is (ADM-1, R129).
Route::get('/recurringItems/{recurringItemId}/neighbors', [ReadRecurringItemNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'recurringItem', addressesPerson: [VisibilityClass::Account]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/recurringItems/{recurringItemId}/end', [EndRecurringItem::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own, Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(...RecurringItemResources::ENDING_SCOPES),
    RequireIfMatch::of('recurringItemId'),
]);
// A holding of a person the caller may not see by name is refused, as an id that names nothing is (R129).
Route::post('/recurringItems/{recurringItemId}/renew', [RenewRecurringItem::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own, Relationship::Payer]),
    // Its callers are always signed in, or a key, so each is counted as itself, never by the address (SEC-7).
    RateLimit::using(RateLimitClass::SignedInMember),
    // Only a caller who is not the holder and does not pay for them is asked a recent reauthentication.
    CheckReauthentication::using(Reauthentication::RecentForOthers),
    CheckScope::using(...RecurringItemResources::RENEWING_SCOPES),
    // notFound is the charger's, for a payer merged away while the charge was on its way.
    DeclareRefusals::using(RefusalCode::RecurringItemStillRuns, RefusalCode::RecurringItemEnded, RefusalCode::RecurringItemNotRenewable, RefusalCode::NotInGoodStanding, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NoSavedMethod, RefusalCode::PluginNotOffered, RefusalCode::InChargeElsewhere, RefusalCode::PaymentUnderWay, RefusalCode::NotFound, RefusalCode::Unavailable, RefusalCode::PriceChanged),
    KeepIdempotency::class,
    // A repeat sent without a key would renew it, and charge for it, twice (PAY-16).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(202),
    // A renewal pays for the holding as the caller was shown it, so it takes the holding's tag (API-26).
    RequireIfMatch::of('recurringItemId'),
]);
// A person the caller does not reach by the view of people or a relationship is refused, as an id that names nobody is (R129).
Route::get('/people/{personId}/recurringItems', [ListPersonRecurringItems::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/people/{personId}/recurringItems/previewTake', [PreviewItemTake::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own, Relationship::Payer, Relationship::ScopeSubject], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::NotInGoodStanding, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::post('/people/{personId}/recurringItems/take', [TakeItem::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own, Relationship::Payer, Relationship::ScopeSubject], addressesPerson: []), AlsoAsks::using('money.invoiceAdjustment.create', 'money.invoice.pay'),
    // Its callers are always signed in, so each is counted as the person, never by the address (SEC-7).
    RateLimit::using(RateLimitClass::SignedInMember),
    // Only a caller who is not the holder and does not pay for them is asked a recent reauthentication.
    CheckReauthentication::using(Reauthentication::RecentForOthers),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::NotInGoodStanding, RefusalCode::NoUnitFree, RefusalCode::OfferRanOut, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NoSavedMethod, RefusalCode::PluginNotOffered, RefusalCode::InChargeElsewhere, RefusalCode::PaymentUnderWay, RefusalCode::NotFound, RefusalCode::PriceChanged),
    KeepIdempotency::class,
    // A repeat sent without a key would take the item, and charge for it, twice (PAY-16).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(202),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
