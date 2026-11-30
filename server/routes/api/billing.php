<?php

/*
 * The operations of the billing tag (docs/design.md PAY-6, PAY-32, PAY-33, MIG-27, D197): one payer's
 * account, the renewals expected and what each billing run did, an account billed now for what is due
 * today, a membership that renews by invoice, and a renewal resumed that a term given back held. Loaded
 * under /api/v1 in the api group.
 *
 * chargeAccountNow charges a saved method by a hand that is not its payer's, so beside its own permission
 * the operation asks every caller for the permission to charge a saved method for every record, which no
 * key is given (PRM-14, R306), and records the charge under that admin.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Billing\ChargeAccountNow;
use App\Http\Controllers\Api\Billing\ClearRenewalByInvoice;
use App\Http\Controllers\Api\Billing\ListBillingRuns;
use App\Http\Controllers\Api\Billing\ListUpcomingRenewals;
use App\Http\Controllers\Api\Billing\ReadAccount;
use App\Http\Controllers\Api\Billing\ResumeRenewal;
use App\Http\Controllers\Api\Billing\SetRenewalByInvoice;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::get('/people/{personId}/account', [ReadAccount::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer]),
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
// A person the caller does not reach by the view of people or a relationship is refused, as an id that names nobody is (R129).
Route::post('/people/{personId}/account/chargeDue', [ChargeAccountNow::class, '__invoke'])->middleware([
    CheckPermission::byPath(addressesPerson: []), AlsoAsks::using('money.invoiceAdjustment.create', 'money.invoice.pay'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NothingOwed, RefusalCode::PriceUnavailable, RefusalCode::CodeRefused, RefusalCode::CurrencyRefused, RefusalCode::InChargeElsewhere, RefusalCode::PluginNotOffered, RefusalCode::TermEnded, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key could charge the saved method twice (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::put('/memberships/{membershipId}/renewalByInvoice', [SetRenewalByInvoice::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'membershipRenewal'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('membershipId'),
]);
Route::delete('/memberships/{membershipId}/renewalByInvoice', [ClearRenewalByInvoice::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'membershipRenewal'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('membershipId'),
]);
Route::delete('/memberships/{membershipId}/renewalHold', [ResumeRenewal::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'membershipRenewal'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
    RequireIfMatch::of('membershipId'),
]);
