<?php

/*
 * The operations of the billing switch tag (docs/design.md MIG-14, MIG-16, MIG-17): the list of the move
 * off the import source, the one step that moves who bills a membership between the two systems, and the
 * one that switches a storage holding the store billed to this system (MIG-28); and recording the saved
 * methods one payment company handed over to another (PAY-48), which is the billing switch's work. Loaded
 * under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\BillingSwitch\ListBillerSwitches;
use App\Http\Controllers\Api\BillingSwitch\ListShadowCharges;
use App\Http\Controllers\Api\BillingSwitch\RecordHandedOverMethods;
use App\Http\Controllers\Api\BillingSwitch\SwitchMembershipBiller;
use App\Http\Controllers\Api\BillingSwitch\SwitchRecurringItemBiller;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

// A row whose payer the caller may not be given, by name and money, is left out of the list (R129).
Route::get('/billerSwitches', [ListBillerSwitches::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A membership whose holder or payer the caller may not be given, by name and money, is answered not found (R129).
Route::post('/memberships/{membershipId}/switchBiller', [SwitchMembershipBiller::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'billerSwitch', namingPerson: [VisibilityClass::Name, VisibilityClass::Money]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable, RefusalCode::SourceRecordStale, RefusalCode::RunInProgress, RefusalCode::SourceStillRenews, RefusalCode::NoSavedMethod),
    KeepIdempotency::class,
    // Made from the membership's row as the Billing switch page shows it (API-26).
    RequireIfMatch::of('billerSwitch'),
]);
// A holding is its holder's account: one the caller may not see is answered not found, as an id that names nothing (R129).
Route::post('/recurringItems/{recurringItemId}/switchBiller', [SwitchRecurringItemBiller::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'billerSwitch'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    KeepIdempotency::class,
    RequireIfMatch::of('recurringItemId'),
]);
Route::post('/paymentPlugins/{pluginId}/recordHandedOverMethods', [RecordHandedOverMethods::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'billerSwitch'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::PluginNotOffered),
    AnswerStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
// A row whose payer the caller may not be given, by name and money, is left out of the list (R129).
Route::get('/shadowCharges', [ListShadowCharges::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'billerSwitch'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
