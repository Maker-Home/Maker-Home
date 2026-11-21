<?php

/*
 * The operations of the payments tag (docs/design.md PAY-3, PAY-9, PAY-16, PAY-19, PAY-48, D197): a
 * person's saved payment methods and removing one, an invoice charged to its payer's saved method, a
 * charge read until it is settled, the charges listed with those stuck, a stuck charge settled by hand, and saved methods handed over between
 * payment companies, and the payment settings as their page reads them. Loaded under /api/v1 in the api group.
 *
 * payInvoiceWithSavedMethod asks a recent reauthentication of others alone: the payer paying their own invoice
 * is asked none, and an admin who charges it for the payer is asked a recent one (D197, SEC-59).
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Payments\ListCharges;
use App\Http\Controllers\Api\Payments\ListPersonPaymentMethods;
use App\Http\Controllers\Api\Payments\PayInvoiceWithSavedMethod;
use App\Http\Controllers\Api\Payments\ReadCharge;
use App\Http\Controllers\Api\Payments\ReadPaymentSettings;
use App\Http\Controllers\Api\Payments\RecordHandedOverMethods;
use App\Http\Controllers\Api\Payments\RemovePaymentMethod;
use App\Http\Controllers\Api\Payments\SettleChargeByHand;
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

// A person whose name the caller may not see is answered not found, as an id that names nobody (R129).
Route::get('/people/{personId}/paymentMethods', [ListPersonPaymentMethods::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MoneyPaymentMethodView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::delete('/people/{personId}/paymentMethods/{paymentMethodId}', [RemovePaymentMethod::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MoneyPaymentMethodChange),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
Route::post('/invoices/{invoiceId}/savedMethodCharges', [PayInvoiceWithSavedMethod::class, '__invoke'])->middleware([
    // Its answer may hold no charge, so it names the payer the charge's fields are seen for.
    CheckPermission::namingPerson(Permission::MoneyInvoicePay, VisibilityClass::Money, VisibilityClass::Name),
    // Its callers are always signed in, so each is counted as the person, never by the address (SEC-7).
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::RecentForOthers),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused, RefusalCode::NothingOwed, RefusalCode::PriceChanged, RefusalCode::NoSavedMethod, RefusalCode::PluginNotOffered, RefusalCode::InChargeElsewhere, RefusalCode::TermEnded, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would charge the saved method twice (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(202),
    RequireIfMatch::of('invoiceId'),
]);
Route::get('/charges', [ListCharges::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyPaymentList),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/charges/{chargeId}', [ReadCharge::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyPaymentView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/charges/{chargeId}/handSettlements', [SettleChargeByHand::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyChargeSettleByHand),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ChargeNotStuck),
    KeepIdempotency::class,
    // A repeat sent without a key could record the money twice (PAY-16).
    RequireIdempotencyKey::class,
    RequireIfMatch::of('chargeId'),
]);
Route::post('/paymentPlugins/{pluginId}/handedOverMethods', [RecordHandedOverMethods::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneySwitchManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::PluginNotOffered),
    AnswerStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
// The payment settings page's one read: the matrix and the refunds of imported payments (PAY-4, ADM-18).
Route::get('/paymentSettings', [ReadPaymentSettings::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemSettingView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
