<?php

/*
 * The operations of the purchases tag (docs/design.md PAY-2, AGR-2, SEC-12, SEC-13, PAY-17, PAY-18): a
 * purchase read, an agreement it asks signed, a discount code and a donation set and cleared, completed with
 * nothing to pay, canceled, and a checkout of it started.
 * Loaded under /api/v1 in the api group. The operation that makes a purchase is its type's own.
 *
 * Every one is public: the purchase's secret, sent in the body or, for the read, in the query, is the
 * credential, and its id alone is none. Starting its checkout is counted as public payment forms are, by
 * the address (SEC-12).
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Purchases\CancelPurchase;
use App\Http\Controllers\Api\Purchases\ClearPurchaseDiscountCode;
use App\Http\Controllers\Api\Purchases\ClearPurchaseDonation;
use App\Http\Controllers\Api\Purchases\CompletePurchase;
use App\Http\Controllers\Api\Purchases\ReadPurchase;
use App\Http\Controllers\Api\Purchases\SetPurchaseDiscountCode;
use App\Http\Controllers\Api\Purchases\SetPurchaseDonation;
use App\Http\Controllers\Api\Purchases\SignPurchaseAgreement;
use App\Http\Controllers\Api\Purchases\StartPurchaseCheckout;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use App\Support\Purchases\PurchaseTypes;
use Illuminate\Support\Facades\Route;

// The refusals of paying a purchase now, which starting its checkout and completing it both answer.
$paying = [RefusalCode::PurchaseExpired, RefusalCode::PaymentUnderWay, RefusalCode::AgreementNeeded, ...PurchaseTypes::REFUSALS];

// The refusals of beginning a checkout at a plugin, as the checkouts tag declares them.
$beginning = [RefusalCode::ReturnAddressRefused, RefusalCode::ChallengeNeeded, RefusalCode::CheckoutPaused, RefusalCode::OverLimit, RefusalCode::PluginNotOffered, RefusalCode::Unavailable];

Route::get('/purchases/{purchaseId}', [ReadPurchase::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::post('/purchases/{purchaseId}/agreementSignatures', [SignPurchaseAgreement::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    // guardianNeeded: a person under 18 whose waiver a parent or guardian signs, which the purchase takes no signature for.
    DeclareRefusals::using(RefusalCode::PurchaseExpired, RefusalCode::VersionNotCurrent, RefusalCode::GuardianNeeded),
    KeepIdempotency::class,
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::put('/purchases/{purchaseId}/discountCode', [SetPurchaseDiscountCode::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::CodeRefused, RefusalCode::PurchaseExpired, RefusalCode::PaymentUnderWay, RefusalCode::CurrencyRefused, RefusalCode::PriceUnavailable),
    RequireIfMatch::of('purchaseId'),
]);
Route::delete('/purchases/{purchaseId}/discountCode', [ClearPurchaseDiscountCode::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::PurchaseExpired, RefusalCode::PaymentUnderWay, RefusalCode::CurrencyRefused, RefusalCode::PriceUnavailable),
    RequireIfMatch::of('purchaseId'),
]);
Route::put('/purchases/{purchaseId}/donation', [SetPurchaseDonation::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    // unavailable: donations are not taken on this server. unknownReference: the price is no donation's paid
    // once that anyone may give. A code kept with it that no longer holds is taken off, and refuses nothing.
    DeclareRefusals::using(RefusalCode::Unavailable, RefusalCode::UnknownReference, RefusalCode::CurrencyRefused, RefusalCode::PurchaseExpired, RefusalCode::PaymentUnderWay, RefusalCode::PriceUnavailable),
    RequireIfMatch::of('purchaseId'),
]);
Route::delete('/purchases/{purchaseId}/donation', [ClearPurchaseDonation::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::PurchaseExpired, RefusalCode::PaymentUnderWay, RefusalCode::CurrencyRefused, RefusalCode::PriceUnavailable),
    RequireIfMatch::of('purchaseId'),
]);
Route::post('/purchases/{purchaseId}/completion', [CompletePurchase::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    // priceUnavailable and currencyRefused: the price quote, pricing it without a code that no longer holds.
    DeclareRefusals::using(RefusalCode::PaymentNeeded, RefusalCode::Unavailable, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, ...$paying),
    KeepIdempotency::class,
    RequireIfMatch::of('purchaseCompletion'),
]);
Route::post('/purchases/{purchaseId}/cancellation', [CancelPurchase::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::PaymentUnderWay),
    RequireIfMatch::of('purchaseId'),
]);
Route::post('/purchases/{purchaseId}/checkouts', [StartPurchaseCheckout::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::Checkout),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    // priceUnavailable and currencyRefused: the price quote, pricing it without a code that no longer holds.
    // priceChanged: what the checkout would be for is not expectedTotal.
    DeclareRefusals::using(RefusalCode::NothingOwed, RefusalCode::MethodAlreadySaved, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::PriceChanged, ...$paying, ...$beginning),
    KeepIdempotency::class,
    // A repeat sent without a key would begin a second checkout of the same purchase (API-4).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
