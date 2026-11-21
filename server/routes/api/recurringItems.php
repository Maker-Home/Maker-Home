<?php

/*
 * The operations of the recurringItems tag (docs/design.md SVC-2 to SVC-8, SVC-11, SVC-12): who holds an
 * extra item, taking one and assigning one, ending one and renewing one, and a unit with its holder and
 * found empty. Loaded
 * under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\RecurringItems\AssignItem;
use App\Http\Controllers\Api\RecurringItems\ConfirmUnitEmpty;
use App\Http\Controllers\Api\RecurringItems\EndRecurringItem;
use App\Http\Controllers\Api\RecurringItems\ListPersonRecurringItems;
use App\Http\Controllers\Api\RecurringItems\ListRecurringItems;
use App\Http\Controllers\Api\RecurringItems\PreviewItemTake;
use App\Http\Controllers\Api\RecurringItems\ReadItemUnit;
use App\Http\Controllers\Api\RecurringItems\ReadRecurringItem;
use App\Http\Controllers\Api\RecurringItems\RenewRecurringItem;
use App\Http\Controllers\Api\RecurringItems\TakeItem;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use App\Services\Items\RecurringItemAnswers;
use Illuminate\Support\Facades\Route;

Route::get('/recurringItems', [ListRecurringItems::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersRecurringItemList),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference),
]);
Route::post('/recurringItems', [AssignItem::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersRecurringItemAssign),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    // A person whose account the caller may not see is unknownReference, as one not on file (R129);
    // notFound is the charger's, for a payer merged away while the charge was on its way.
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::NoUnitFree, RefusalCode::OfferRanOut, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NoSavedMethod, RefusalCode::PluginNotOffered, RefusalCode::InChargeElsewhere, RefusalCode::PaymentUnderWay, RefusalCode::NotFound, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would assign the item, and charge for it, twice (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(202),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// A monthly donation's stop link reaches that one recurring item: read and ended, with no sign-in (PAY-18, SEC-32).
Route::get('/recurringItems/{recurringItemId}', [ReadRecurringItem::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersRecurringItemView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::StopDonationLink),
]);
Route::put('/recurringItems/{recurringItemId}/ending', [EndRecurringItem::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersRecurringItemTake),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(...RecurringItemAnswers::ENDING_SCOPES),
    RequireIfMatch::of('recurringItemId'),
]);
// A holding of a person the caller may not see by name is answered not found, as an id that names nothing (R129).
Route::post('/recurringItems/{recurringItemId}/renewals', [RenewRecurringItem::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersRecurringItemTake),
    // Its callers are always signed in, or a key, so each is counted as itself, never by the address (SEC-7).
    RateLimit::using(RateLimitClass::SignedInMember),
    // Only a caller who is not the holder and does not pay for them is asked a recent reauthentication.
    CheckReauthentication::using(Reauthentication::RecentForOthers),
    CheckScope::using(...RecurringItemAnswers::RENEWING_SCOPES),
    // notFound is the charger's, for a payer merged away while the charge was on its way.
    DeclareRefusals::using(RefusalCode::RecurringItemStillRuns, RefusalCode::RecurringItemEnded, RefusalCode::RecurringItemNotRenewable, RefusalCode::NotInGoodStanding, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NoSavedMethod, RefusalCode::PluginNotOffered, RefusalCode::InChargeElsewhere, RefusalCode::PaymentUnderWay, RefusalCode::NotFound, RefusalCode::Unavailable, RefusalCode::PriceChanged),
    KeepIdempotency::class,
    // A repeat sent without a key would renew it, and charge for it, twice (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(202),
    // A renewal pays for the holding as the caller was shown it, so it takes the holding's tag (API-26).
    RequireIfMatch::of('recurringItemId'),
]);
// A person whose name the caller may not see is answered not found, as an id that names nobody (R129).
Route::get('/people/{personId}/recurringItems', [ListPersonRecurringItems::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersRecurringItemView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/people/{personId}/itemTakePreviews', [PreviewItemTake::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersRecurringItemTake),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::NotInGoodStanding, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::post('/people/{personId}/itemTakes', [TakeItem::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersRecurringItemTake),
    // Its callers are always signed in, so each is counted as the person, never by the address (SEC-7).
    RateLimit::using(RateLimitClass::SignedInMember),
    // Only a caller who is not the holder and does not pay for them is asked a recent reauthentication.
    CheckReauthentication::using(Reauthentication::RecentForOthers),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::NotInGoodStanding, RefusalCode::NoUnitFree, RefusalCode::OfferRanOut, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NoSavedMethod, RefusalCode::PluginNotOffered, RefusalCode::InChargeElsewhere, RefusalCode::PaymentUnderWay, RefusalCode::NotFound, RefusalCode::PriceChanged),
    KeepIdempotency::class,
    // A repeat sent without a key would take the item, and charge for it, twice (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(202),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/itemUnits/{itemUnitId}', [ReadItemUnit::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersItemUnitView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/itemUnits/{itemUnitId}/releases', [ConfirmUnitEmpty::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersItemUnitManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnitNotHeld, RefusalCode::RecurringItemStillRuns, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would be refused, where the first was taken, as a unit held by nobody.
    RequireIdempotencyKey::class,
    RequireIfMatch::of('itemUnitId'),
]);
