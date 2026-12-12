<?php

/*
 * The operations of the checkouts tag (docs/design.md PAY-2, PAY-4, PAY-9, PAY-24, PAY-25, PAY-46, D130,
 * D137, SEC-12, SEC-18; decisions 23 to 25 of the plan): the payment plugins on offer and the script of
 * one that shows its own fields, a checkout started, completed with the payer's entry, read and tried again
 * after a decline, and a checkout that saves or replaces a payment method and charges nothing. Loaded under
 * /api/v1 in the api group.
 *
 * A checkout may pay a purchase, which completing and retrying it ask again (PAY-2).
 *
 * Completing, reading and trying a checkout again are public: the checkout's secret, sent in the body or,
 * for the read, in the query, is the credential, and its id alone is none. The writes that start or
 * complete a checkout are counted as public payment forms are, together, by the address (SEC-12); saving
 * and replacing a method are always called signed in, so they are counted as the person.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Checkouts\CompleteCheckout;
use App\Http\Controllers\Api\Checkouts\ListPaymentPlugins;
use App\Http\Controllers\Api\Checkouts\ReadCheckout;
use App\Http\Controllers\Api\Checkouts\ReadPaymentPluginCheckoutScript;
use App\Http\Controllers\Api\Checkouts\ReplacePaymentMethod;
use App\Http\Controllers\Api\Checkouts\RetryCheckout;
use App\Http\Controllers\Api\Checkouts\SavePaymentMethod;
use App\Http\Controllers\Api\Checkouts\StartCheckout;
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
use App\Support\Purchases\PurchaseTypes;
use Illuminate\Support\Facades\Route;

// The refusals of beginning a checkout at a plugin, which every start and retry can pass on: the checkout
// guard's among them, overLimit for a source at its number, a signed-in payer's own included.
$beginning = [RefusalCode::ReturnAddressRefused, RefusalCode::ChallengeNeeded, RefusalCode::CheckoutPaused, RefusalCode::OverLimit, RefusalCode::PluginNotOffered, RefusalCode::Unavailable];

// The refusals of paying a purchase now, which completing and retrying a checkout of one answer.
$purchase = [RefusalCode::PurchaseExpired, RefusalCode::PaymentUnderWay, RefusalCode::AgreementNeeded, ...PurchaseTypes::REFUSALS];

Route::get('/paymentPlugins', [ListPaymentPlugins::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::get('/paymentPlugins/{pluginId}/checkoutScript', [ReadPaymentPluginCheckoutScript::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::post('/checkouts', [StartCheckout::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::ScopeSubject], ownRecords: true), AlsoAsks::using('money.checkout.mine.create'),
    RateLimit::using(RateLimitClass::Checkout),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::PayLink, TokenScope::HandOver),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::MethodAlreadySaved, RefusalCode::CurrencyRefused, RefusalCode::InChargeElsewhere, RefusalCode::NothingOwed, RefusalCode::TermEnded, ...$beginning),
    KeepIdempotency::class,
    // A repeat sent without a key would begin a second checkout of the same invoices (API-4).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::post('/checkouts/{checkoutId}/complete', [CompleteCheckout::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::Checkout),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    // codeRefused: the discount code kept with a purchase can no longer be used when its charge is ordered.
    DeclareRefusals::using(RefusalCode::NothingOwed, RefusalCode::PluginNotOffered, RefusalCode::CurrencyRefused, RefusalCode::InChargeElsewhere, RefusalCode::TermEnded, RefusalCode::CheckoutExpired, RefusalCode::OverLimit, RefusalCode::CheckoutPaused, RefusalCode::Unavailable, RefusalCode::CodeRefused, ...$purchase),
    KeepIdempotency::class,
    // A completion orders a charge (API-4, PAY-16).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::get('/checkouts/{checkoutId}', [ReadCheckout::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::post('/checkouts/{checkoutId}/retry', [RetryCheckout::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::Checkout),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::NotFailed, RefusalCode::NothingOwed, RefusalCode::CheckoutExpired, ...$beginning, ...$purchase),
    KeepIdempotency::class,
    // A repeat sent without a key would begin the checkout a third time (API-4).
    RequireIdempotencyKey::class,
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::post('/people/{personId}/paymentMethods/save', [SavePaymentMethod::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own, Relationship::ScopeSubject], addressesPerson: []),
    // Its callers are always signed in, so each is counted as the person, never by the address (CH-25).
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::HandOver),
    DeclareRefusals::using(RefusalCode::MethodAlreadySaved, ...$beginning),
    KeepIdempotency::class,
    // A repeat sent without a key would begin a second saving (API-4).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::post('/people/{personId}/paymentMethods/replace', [ReplacePaymentMethod::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own, Relationship::ScopeSubject], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(...$beginning),
    KeepIdempotency::class,
    // A repeat sent without a key would begin a second replacement (API-4).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
