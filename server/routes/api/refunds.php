<?php

/*
 * The operations of the refunds tag (PAY-10, PAY-11, PAY-16, SEC-59): a refund of a payment ordered, then
 * confirmed with a reauthentication, read until it settles, listed with those stuck, and settled by hand
 * where it is stuck; and a refund made outside recorded.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Refunds\ConfirmRefundOrder;
use App\Http\Controllers\Api\Refunds\ListRefundOrderLines;
use App\Http\Controllers\Api\Refunds\ListRefundOrders;
use App\Http\Controllers\Api\Refunds\OrderRefund;
use App\Http\Controllers\Api\Refunds\ReadRefundOrder;
use App\Http\Controllers\Api\Refunds\ReadRefundOrderNeighbors;
use App\Http\Controllers\Api\Refunds\RecordExternalRefund;
use App\Http\Controllers\Api\Refunds\SettleRefundByHand;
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

Route::post('/payments/{paymentId}/refundOrders', [OrderRefund::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotRefundableHere, RefusalCode::PluginNotOffered, RefusalCode::CurrencyRefused, RefusalCode::UnknownReference, RefusalCode::RefundTooLarge, RefusalCode::PartRefundNotOffered, RefusalCode::PaidThroughStays, RefusalCode::PaymentDisputed, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would order the refund twice (PAY-16).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/refundOrders', [ListRefundOrders::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/refundOrders/{refundOrderId}', [ReadRefundOrder::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/refundOrders/{refundOrderId}/lines', [ListRefundOrderLines::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'refundOrder', alsoFor: [Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// An order's place in the list of orders to give money back, read as the list is: under its permission, only
// to a caller who sees every payer's money and name; one whose payer the caller may not be given is refused,
// as an id that names nothing is (ADM-1, SEC-10).
Route::get('/refundOrders/{refundOrderId}/neighbors', [ReadRefundOrderNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'refundOrder', addressesPerson: [VisibilityClass::Money]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/refundOrders/{refundOrderId}/confirm', [ConfirmRefundOrder::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::RefundOrderLapsed, RefusalCode::RefundTooLarge, RefusalCode::PaymentDisputed, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would be asked of the payment company again (PAY-16).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(202),
    RequireIfMatch::of('refundOrderId'),
]);
Route::post('/refundOrders/{refundOrderId}/settle', [SettleRefundByHand::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::RefundNotStuck),
    KeepIdempotency::class,
    // A repeat sent without a key could record the money twice (PAY-16).
    RequireIdempotencyKey::class,
    RequireIfMatch::of('refundOrderId'),
]);
Route::post('/payments/{paymentId}/refunds', [RecordExternalRefund::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused, RefusalCode::RefundTooLarge, RefusalCode::UnknownReference, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would record the money as gone back twice (PAY-16).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
