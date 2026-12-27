<?php

/*
 * The operations of the billing tag (PAY-6, PAY-32, PAY-33, MIG-27, PAY-19): one payer's account, the
 * renewals expected and what each billing run did, and an account billed now for what is due today.
 *
 * chargeAccountNow charges a saved method by a hand that is not its payer's, so beside its own permission
 * the operation asks every caller for the permission to charge a saved method for every record, which no
 * key is given (PRM-14), and records the charge under that admin.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Billing\ChargeAccountNow;
use App\Http\Controllers\Api\Billing\ListBillingRuns;
use App\Http\Controllers\Api\Billing\ListPersonBilledThings;
use App\Http\Controllers\Api\Billing\ListUpcomingRenewals;
use App\Http\Controllers\Api\Billing\ReadAccount;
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
use Illuminate\Support\Facades\Route;

Route::get('/people/{personId}/account', [ReadAccount::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// The things billed to a payer, read by whoever reads their account (PRM-15).
Route::get('/people/{personId}/billedThings', [ListPersonBilledThings::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'account', alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer], addressesPerson: [VisibilityClass::Money]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/upcomingRenewals', [ListUpcomingRenewals::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'billingRun'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/billingRuns', [ListBillingRuns::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A person the caller does not reach by the view of people or a relationship is refused, as an id that names nobody is (SEC-10).
Route::post('/people/{personId}/account/chargeDue', [ChargeAccountNow::class, '__invoke'])->middleware([
    CheckPermission::byPath(addressesPerson: []), AlsoAsks::using('money.invoiceAdjustment.create', 'money.invoice.pay'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NothingOwed, RefusalCode::PriceUnavailable, RefusalCode::CodeRefused, RefusalCode::CurrencyRefused, RefusalCode::InChargeElsewhere, RefusalCode::PluginNotOffered, RefusalCode::TermEnded, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key could charge the saved method twice (PAY-16).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
