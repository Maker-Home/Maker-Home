<?php

/*
 * The operations of the payments tag (docs/design.md PAY-3, PAY-9, PAY-16, PAY-19, PAY-48, D197): a
 * person's saved payment methods and removing one, an invoice charged to its payer's saved method, a
 * charge read until it is settled, and saved methods handed over between payment companies. Loaded under
 * /api/v1 in the api group.
 *
 * payInvoiceWithSavedMethod declares no fresh proof on its route, because the payer paying their own
 * invoice is asked for none; an admin who charges it for the payer is asked for a recent one by the
 * operation itself, which answers `freshProofNeeded` as the layer's step would (D197, SEC-59).
 */

declare(strict_types=1);

use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Payments\ListPersonPaymentMethods;
use App\Http\Controllers\Api\Payments\PayInvoiceWithSavedMethod;
use App\Http\Controllers\Api\Payments\ReadCharge;
use App\Http\Controllers\Api\Payments\RecordHandedOverMethods;
use App\Http\Controllers\Api\Payments\RemovePaymentMethod;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use Illuminate\Support\Facades\Route;

// A person whose name the caller may not see is answered not found, as an id that names nobody (R129).
Route::get('/people/{personId}/paymentMethods', [ListPersonPaymentMethods::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MoneyPaymentMethodView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything, TokenScope::PersonalToken),
]);
Route::delete('/people/{personId}/paymentMethods/{paymentMethodId}', [RemovePaymentMethod::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MoneyPaymentMethodChange),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckFreshProof::using(FreshProof::Each),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/invoices/{invoiceId}/savedMethodCharges', [PayInvoiceWithSavedMethod::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyInvoicePay),
    RateLimit::using(RateLimitClass::Checkout),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::FreshProofNeeded, RefusalCode::NothingOwed, RefusalCode::NoSavedMethod, RefusalCode::ProviderNotOffered, RefusalCode::InChargeElsewhere),
    KeepIdempotency::class,
    // A repeat sent without a key would charge the saved method twice (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(202),
]);
Route::get('/charges/{chargeId}', [ReadCharge::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyPaymentView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything, TokenScope::PersonalToken),
]);
Route::post('/paymentProviders/{providerId}/handedOverMethods', [RecordHandedOverMethods::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneySwitchManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::Each),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ProviderNotOffered),
    AnswerStatus::using(202),
]);
