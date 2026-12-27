<?php

/*
 * The operations of the payments tag (PAY-10, PAY-12, PAY-19, P7): payments with their receipts, a payment
 * made outside recorded, the payment company's reference of a payment the old system took, and a payment's
 * credit awaiting a decision released.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Payments\ListPaymentPaidLines;
use App\Http\Controllers\Api\Payments\ListPaymentRefunds;
use App\Http\Controllers\Api\Payments\ListPayments;
use App\Http\Controllers\Api\Payments\ListPersonPayments;
use App\Http\Controllers\Api\Payments\ReadPayment;
use App\Http\Controllers\Api\Payments\ReadPaymentNeighbors;
use App\Http\Controllers\Api\Payments\RecordExternalPayment;
use App\Http\Controllers\Api\Payments\ReleasePaymentCredit;
use App\Http\Controllers\Api\Payments\SetPaymentProviderReference;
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

Route::get('/payments', [ListPayments::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/payments/{paymentId}', [ReadPayment::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// The lines a payment paid and its refunds, read by whoever reads the payment.
Route::get('/payments/{paymentId}/paidLines', [ListPaymentPaidLines::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'payment', alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/payments/{paymentId}/refunds', [ListPaymentRefunds::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'payment', alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A payment's place in the list of payments, read as the list is: under its permission, only to a caller who
// sees every payer's money and name; one whose payer the caller may not be given is refused, as an id that
// names nothing is (ADM-1, SEC-10).
Route::get('/payments/{paymentId}/neighbors', [ReadPaymentNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'payment', addressesPerson: [VisibilityClass::Money]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A person the caller does not reach by the view of people or a relationship is refused, as an id that names nobody is (SEC-10).
Route::get('/people/{personId}/payments', [ListPersonPayments::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer], addressesPerson: [VisibilityClass::Money]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// The payment company's id for the charge of a payment the old system took, read from the company and held
// to the payment before it is kept (PAY-10). A PUT: the same id twice is the same as once.
Route::put('/payments/{paymentId}/providerReference', [SetPaymentProviderReference::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'payment'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotRefundableHere, RefusalCode::PluginNotOffered, RefusalCode::ChargeNotMatched, RefusalCode::Unavailable, RefusalCode::RefundUnderWay),
    RequireIfMatch::of('paymentId'),
]);
Route::post('/invoices/{invoiceId}/payments', [RecordExternalPayment::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NothingOwed, RefusalCode::CurrencyRefused, RefusalCode::InChargeElsewhere, RefusalCode::TermEnded, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would move the money twice (PAY-16).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::post('/payments/{paymentId}/releaseCredit', [ReleasePaymentCredit::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::RefundUnderWay, RefusalCode::Unavailable),
    KeepIdempotency::class,
    RequireIfMatch::of('paymentId'),
]);
