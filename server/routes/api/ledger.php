<?php

/*
 * The operations of the ledger tag (docs/design.md PAY-5, PAY-12, PAY-13, PAY-19, PAY-41, P7): invoices
 * and what they come to, payments with their receipts, what a person owes and has in credit, an invoice
 * raised by hand, a void or an amount waived, a payment made outside, a refund made outside, a payment's
 * credit awaiting a decision released, and a payout of credit ordered, then confirmed, and read back with
 * where it stands. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Ledger\AdjustInvoice;
use App\Http\Controllers\Api\Ledger\ConfirmCreditPayout;
use App\Http\Controllers\Api\Ledger\ListInvoices;
use App\Http\Controllers\Api\Ledger\ListPayments;
use App\Http\Controllers\Api\Ledger\ListPersonCreditPayoutOrders;
use App\Http\Controllers\Api\Ledger\ListPersonInvoices;
use App\Http\Controllers\Api\Ledger\ListPersonPayments;
use App\Http\Controllers\Api\Ledger\OrderCreditPayout;
use App\Http\Controllers\Api\Ledger\RaiseInvoice;
use App\Http\Controllers\Api\Ledger\ReadCreditPayoutOrder;
use App\Http\Controllers\Api\Ledger\ReadInvoice;
use App\Http\Controllers\Api\Ledger\ReadInvoiceNeighbors;
use App\Http\Controllers\Api\Ledger\ReadPayment;
use App\Http\Controllers\Api\Ledger\RecordOutsidePayment;
use App\Http\Controllers\Api\Ledger\RecordOutsideRefund;
use App\Http\Controllers\Api\Ledger\ReleasePaymentCredit;
use App\Http\Controllers\Api\Ledger\SetPaymentCompanyReference;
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

Route::get('/invoices', [ListInvoices::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/invoices', [RaiseInvoice::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    // A payer the caller may not be given is answered as one not on file before anything is written (R129);
    // notFound stays declared because the answer is a person's record, which the answer writer withholds.
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NotFound, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would move the money twice (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/invoices/{invoiceId}', [ReadInvoice::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer, Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    // A case's link reads an invoice of its own case and no other of the payer's (SEC-32, R338).
    CheckScope::using(TokenScope::Everything, TokenScope::PayLink),
]);
// An invoice's place in the list of invoices, read as the list is; one whose payer the caller may not name
// is answered not found, as an id that names nothing (R129).
Route::get('/invoices/{invoiceId}/neighbors', [ReadInvoiceNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'invoice', namingPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/invoices/{invoiceId}/adjust', [AdjustInvoice::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::CurrencyRefused, RefusalCode::NothingOwed, RefusalCode::RefundUnderWay, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would move the money twice (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::post('/invoices/{invoiceId}/recordOutsidePayment', [RecordOutsidePayment::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NothingOwed, RefusalCode::CurrencyRefused, RefusalCode::InChargeElsewhere, RefusalCode::TermEnded, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would move the money twice (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// A person whose name the caller may not see is answered not found, as an id that names nobody (R129).
Route::get('/people/{personId}/invoices', [ListPersonInvoices::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer, Relationship::ScopeSubject], namingPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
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
Route::post('/payments/{paymentId}/releaseCredit', [ReleasePaymentCredit::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::RefundUnderWay, RefusalCode::Unavailable),
    KeepIdempotency::class,
    RequireIfMatch::of('paymentId'),
]);
Route::post('/payments/{paymentId}/recordOutsideRefund', [RecordOutsideRefund::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused, RefusalCode::RefundTooLarge, RefusalCode::UnknownReference, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would record the money as gone back twice (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// A person whose name the caller may not see is answered not found, as an id that names nobody (R129).
Route::get('/people/{personId}/payments', [ListPersonPayments::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer], namingPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/people/{personId}/account/payOutCredit', [OrderCreditPayout::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotEnoughCredit, RefusalCode::CurrencyRefused, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would move the money twice (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// A person whose name the caller may not see is answered not found, as an id that names nobody (R129).
Route::get('/people/{personId}/creditPayoutOrders', [ListPersonCreditPayoutOrders::class, '__invoke'])->middleware([
    CheckPermission::byPath(namingPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/creditPayoutOrders/{creditPayoutOrderId}', [ReadCreditPayoutOrder::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/creditPayoutOrders/{creditPayoutOrderId}/confirm', [ConfirmCreditPayout::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotEnoughCredit, RefusalCode::PayoutOrderLapsed, RefusalCode::Unavailable),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// The payment company's id for the charge of a payment the old system took, read from the company and held
// to the payment before it is kept (PAY-10, D217). A PUT: the same id twice is the same as once.
Route::put('/payments/{paymentId}/companyReference', [SetPaymentCompanyReference::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'payment'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotRefundableHere, RefusalCode::PluginNotOffered, RefusalCode::ChargeNotMatched, RefusalCode::Unavailable, RefusalCode::RefundUnderWay),
    RequireIfMatch::of('paymentId'),
]);
