<?php

/*
 * The operations of the payment reports tag (docs/design.md PAY-10, PAY-11, PAY-16, SEC-59): the payment
 * company's id for the charge of a payment the old system took, given and checked; a refund of a payment ordered, then confirmed with a reauthentication, read until it settles, listed with those stuck,
 * and settled by hand where it is stuck; and the disputes payment companies reported, listed, read and noted. Loaded under /api/v1 in
 * the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\PaymentReports\AddDisputeNote;
use App\Http\Controllers\Api\PaymentReports\ConfirmRefundOrder;
use App\Http\Controllers\Api\PaymentReports\ListDisputes;
use App\Http\Controllers\Api\PaymentReports\ListRefundOrders;
use App\Http\Controllers\Api\PaymentReports\OrderRefund;
use App\Http\Controllers\Api\PaymentReports\ReadDispute;
use App\Http\Controllers\Api\PaymentReports\ReadRefundOrder;
use App\Http\Controllers\Api\PaymentReports\SetPaymentCompanyReference;
use App\Http\Controllers\Api\PaymentReports\SettleRefundByHand;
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

// The payment company's id for the charge of a payment the old system took, read from the company and held
// to the payment before it is kept (PAY-10, D217). A PUT: the same id twice is the same as once.
Route::put('/payments/{paymentId}/companyReference', [SetPaymentCompanyReference::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyPaymentRefund),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotRefundableHere, RefusalCode::PluginNotOffered, RefusalCode::ChargeNotMatched, RefusalCode::Unavailable, RefusalCode::RefundUnderWay),
    RequireIfMatch::of('paymentId'),
]);
Route::post('/payments/{paymentId}/refundOrders', [OrderRefund::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyPaymentRefund),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotRefundableHere, RefusalCode::PluginNotOffered, RefusalCode::CurrencyRefused, RefusalCode::UnknownReference, RefusalCode::RefundTooLarge, RefusalCode::PartRefundNotOffered, RefusalCode::PaidThroughStays, RefusalCode::PaymentDisputed, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would order the refund twice (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/refundOrders', [ListRefundOrders::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyPaymentList),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/refundOrders/{refundOrderId}', [ReadRefundOrder::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyPaymentView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/refundOrders/{refundOrderId}/confirmations', [ConfirmRefundOrder::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyPaymentRefund),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::RefundOrderLapsed, RefusalCode::RefundTooLarge, RefusalCode::PaymentDisputed, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would be asked of the payment company again (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(202),
    RequireIfMatch::of('refundOrderId'),
]);
Route::post('/refundOrders/{refundOrderId}/handSettlements', [SettleRefundByHand::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyPaymentRefund),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::RefundNotStuck),
    KeepIdempotency::class,
    // A repeat sent without a key could record the money twice (PAY-16).
    RequireIdempotencyKey::class,
    RequireIfMatch::of('refundOrderId'),
]);
Route::get('/disputes', [ListDisputes::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyDisputeView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/disputes/{disputeId}', [ReadDispute::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyDisputeView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/disputes/{disputeId}/notes', [AddDisputeNote::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyDisputeWork),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would write the note twice.
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
