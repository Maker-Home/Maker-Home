<?php

/*
 * The operations of the credit payouts tag (docs/design.md PAY-41, P7): a payout of a person's credit ordered,
 * then confirmed, and read back with where it stands. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\CreditPayouts\ConfirmCreditPayout;
use App\Http\Controllers\Api\CreditPayouts\ListPersonCreditPayoutOrders;
use App\Http\Controllers\Api\CreditPayouts\OrderCreditPayout;
use App\Http\Controllers\Api\CreditPayouts\ReadCreditPayoutOrder;
use App\Http\Controllers\Api\CreditPayouts\ReadCreditPayoutOrderNeighbors;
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

Route::post('/people/{personId}/creditPayoutOrders', [OrderCreditPayout::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotEnoughCredit, RefusalCode::CurrencyRefused, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would move the money twice (PAY-16).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// A person the caller does not reach by the view of people or a relationship is refused, as an id that names nobody is (R129).
Route::get('/people/{personId}/creditPayoutOrders', [ListPersonCreditPayoutOrders::class, '__invoke'])->middleware([
    CheckPermission::byPath(addressesPerson: [VisibilityClass::Money]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// An order's place in the list of its payer's orders, read as the list is; a person the caller does not reach,
// or whose money they may not see, is refused, as an id that names nobody is, and the order the path names is answered or
// missing as reading it is (R129). The list takes no filter (ADM-1).
Route::get('/people/{personId}/creditPayoutOrders/{creditPayoutOrderId}/neighbors', [ReadCreditPayoutOrderNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'creditPayoutOrder', addressesPerson: [VisibilityClass::Money]),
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
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
