<?php

/*
 * The operations of the charges tag (PAY-3, PAY-9, PAY-16, PAY-19, PAY-48): a person's saved payment
 * methods and removing one, an invoice charged to its payer's saved method, a charge read until it is
 * settled, the charges listed with those stuck, and a stuck charge settled by hand.
 *
 * payInvoiceWithSavedMethod asks a recent reauthentication of others alone: the payer paying their own
 * invoice is asked none, and an admin who charges it for the payer is asked a recent one (PAY-19, SEC-59).
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Charges\ListChargeLines;
use App\Http\Controllers\Api\Charges\ListCharges;
use App\Http\Controllers\Api\Charges\ListPersonPaymentMethods;
use App\Http\Controllers\Api\Charges\PayInvoiceWithSavedMethod;
use App\Http\Controllers\Api\Charges\ReadCharge;
use App\Http\Controllers\Api\Charges\ReadChargeNeighbors;
use App\Http\Controllers\Api\Charges\RemovePaymentMethod;
use App\Http\Controllers\Api\Charges\SettleChargeByHand;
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

// A person the caller does not reach by the view of people or a relationship is refused, as an id that names nobody is (SEC-10).
Route::get('/people/{personId}/paymentMethods', [ListPersonPaymentMethods::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer], addressesPerson: [VisibilityClass::Money]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::delete('/people/{personId}/paymentMethods/{paymentMethodId}', [RemovePaymentMethod::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own, Relationship::ScopeSubject], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
Route::post('/invoices/{invoiceId}/pay', [PayInvoiceWithSavedMethod::class, '__invoke'])->middleware([
    // Its answer may hold no charge, so it names the payer the charge's fields are seen for.
    CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::ScopeSubject], addressesPerson: [VisibilityClass::Money]),
    // Its callers are always signed in, so each is counted as the person, never by the address (SEC-7).
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::RecentForOthers),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused, RefusalCode::NothingOwed, RefusalCode::PriceChanged, RefusalCode::NoSavedMethod, RefusalCode::PluginNotOffered, RefusalCode::InChargeElsewhere, RefusalCode::TermEnded, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would charge the saved method twice (PAY-16).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(202),
    RequireIfMatch::of('invoiceId'),
]);
Route::get('/charges', [ListCharges::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/charges/{chargeId}', [ReadCharge::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/charges/{chargeId}/lines', [ListChargeLines::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'charge', alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A charge's place in the list of charges, read as the list is: under its permission, only to a caller who
// sees every payer's money and name; one whose payer the caller may not be given is refused, as an id that
// names nothing is (ADM-1, SEC-10).
Route::get('/charges/{chargeId}/neighbors', [ReadChargeNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'charge', addressesPerson: [VisibilityClass::Money]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/charges/{chargeId}/settle', [SettleChargeByHand::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ChargeNotStuck),
    KeepIdempotency::class,
    // A repeat sent without a key could record the money twice (PAY-16).
    RequireIdempotencyKey::class,
    RequireIfMatch::of('chargeId'),
]);
