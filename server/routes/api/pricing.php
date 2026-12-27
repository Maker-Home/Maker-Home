<?php

/*
 * The operations of the pricing tag (PAY-17, PAY-65 to PAY-72, INT-10): the tax table, with the class a
 * service and a program's line are set apart in, the discount codes, and the public price quote.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Pricing\AddTaxRate;
use App\Http\Controllers\Api\Pricing\ChangeDiscountCode;
use App\Http\Controllers\Api\Pricing\CreateDiscountCode;
use App\Http\Controllers\Api\Pricing\EndDiscountCode;
use App\Http\Controllers\Api\Pricing\ListDiscountCodes;
use App\Http\Controllers\Api\Pricing\ListTaxClasses;
use App\Http\Controllers\Api\Pricing\QuotePrice;
use App\Http\Controllers\Api\Pricing\ReadDiscountCode;
use App\Http\Controllers\Api\Pricing\ReadDiscountCodeNeighbors;
use App\Http\Controllers\Api\Pricing\ReadTaxTable;
use App\Http\Controllers\Api\Pricing\SetItemTaxClass;
use App\Http\Controllers\Api\Pricing\SetLineTypeTaxClass;
use App\Http\Controllers\Api\Pricing\SetProgramTaxClass;
use App\Http\Controllers\Api\Pricing\SetTaxClass;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

Route::get('/taxTable', [ReadTaxTable::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/taxClasses', [ListTaxClasses::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'taxTable'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::put('/taxClasses/{taxClassKey}', [SetTaxClass::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::TaxRateNeeded),
    RequireIfMatch::of('taxClassKey'),
]);
Route::put('/lineTypes/{lineType}/taxClass', [SetLineTypeTaxClass::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    RequireIfMatch::of('taxTable'),
]);
// An item not offered is refused, before anything is looked for, to a caller who may not manage every item.
Route::put('/items/{itemId}/taxClass', [SetItemTaxClass::class, '__invoke'])->middleware([
    CheckPermission::byPath(), AlsoAsks::using('members.item.edit'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    RequireIfMatch::of('itemId'),
]);
// A program whose read does not give it to the caller is refused before anything is looked for.
Route::put('/programs/{programId}/lineTypes/{lineType}/taxClass', [SetProgramTaxClass::class, '__invoke'])->middleware([
    CheckPermission::byPath(), AlsoAsks::using('events.program.view'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    RequireIfMatch::of('programId'),
]);
Route::post('/taxClasses/{taxClassKey}/taxes', [AddTaxRate::class, '__invoke'])->middleware([
    CheckPermission::partOf('taxClass'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    SetResponseStatus::using(201),
    KeepIdempotency::class,
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/discountCodes', [ListDiscountCodes::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/discountCodes', [CreateDiscountCode::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused, RefusalCode::UnknownReference, RefusalCode::CodeTaken),
    SetResponseStatus::using(201),
    KeepIdempotency::class,
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/discountCodes/{discountCodeId}', [ReadDiscountCode::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A code's place in the list of codes, read as the list is, under its permission: the list takes no filter (ADM-1).
Route::get('/discountCodes/{discountCodeId}/neighbors', [ReadDiscountCodeNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'discountCode'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::patch('/discountCodes/{discountCodeId}', [ChangeDiscountCode::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    RequireIfMatch::of('discountCodeId'),
]);
Route::delete('/discountCodes/{discountCodeId}', [EndDiscountCode::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('discountCodeId'),
]);
Route::post('/quotePrice', [QuotePrice::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('events.registration.mine.create'),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::CodeRefused, RefusalCode::CurrencyRefused, RefusalCode::PriceUnavailable),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
