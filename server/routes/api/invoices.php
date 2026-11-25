<?php

/*
 * The operations of the invoices tag (docs/design.md PAY-5, PAY-12, PAY-13, P7): invoices and what they come to,
 * listed, read with their place in the list, and raised by hand. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Invoices\ListInvoices;
use App\Http\Controllers\Api\Invoices\ListPersonInvoices;
use App\Http\Controllers\Api\Invoices\RaiseInvoice;
use App\Http\Controllers\Api\Invoices\ReadInvoice;
use App\Http\Controllers\Api\Invoices\ReadInvoiceNeighbors;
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
// is refused, as an id that names nothing is (R129).
Route::get('/invoices/{invoiceId}/neighbors', [ReadInvoiceNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'invoice', namingPerson: [VisibilityClass::Money, VisibilityClass::Name]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A person whose name the caller may not see is refused, as an id that names nobody is (R129).
Route::get('/people/{personId}/invoices', [ListPersonInvoices::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer, Relationship::ScopeSubject], namingPerson: [VisibilityClass::Money, VisibilityClass::Name]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
