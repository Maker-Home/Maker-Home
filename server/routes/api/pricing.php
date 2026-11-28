<?php

/*
 * The operations of the pricing tag (docs/design.md PAY-17, PAY-65 to PAY-72, INT-10): the tax table, with
 * the class a service, a general event's own line and a course's line are set apart in, the discount codes, and the public price quote. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Pricing\AddTaxRate;
use App\Http\Controllers\Api\Pricing\ChangeDiscountCode;
use App\Http\Controllers\Api\Pricing\ChangeTaxClass;
use App\Http\Controllers\Api\Pricing\CreateDiscountCode;
use App\Http\Controllers\Api\Pricing\ListDiscountCodeClaims;
use App\Http\Controllers\Api\Pricing\ListDiscountCodes;
use App\Http\Controllers\Api\Pricing\QuotePrice;
use App\Http\Controllers\Api\Pricing\ReadDiscountCode;
use App\Http\Controllers\Api\Pricing\ReadDiscountCodeNeighbors;
use App\Http\Controllers\Api\Pricing\ReadTaxTable;
use App\Http\Controllers\Api\Pricing\ReleaseDiscountCodeClaim;
use App\Http\Controllers\Api\Pricing\SetCourseTaxClass;
use App\Http\Controllers\Api\Pricing\SetEventTaxClass;
use App\Http\Controllers\Api\Pricing\SetItemTaxClass;
use App\Http\Controllers\Api\Pricing\SetLineTypeTaxClass;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::get('/taxTable', [ReadTaxTable::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::put('/taxClasses/{taxClassKey}', [ChangeTaxClass::class, '__invoke'])->middleware([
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
// A draft or private event is refused, before anything is looked for, to a caller who does not read every event.
Route::put('/events/{eventId}/lineTypes/{lineType}/taxClass', [SetEventTaxClass::class, '__invoke'])->middleware([
    CheckPermission::byPath(), AlsoAsks::using('events.event.view'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::EventCanceled, RefusalCode::SetOnTheCourse),
    RequireIfMatch::of('eventId'),
]);
// A course whose read does not give it to the caller is refused before anything is looked for.
Route::put('/courses/{courseId}/lineTypes/{lineType}/taxClass', [SetCourseTaxClass::class, '__invoke'])->middleware([
    CheckPermission::byPath(), AlsoAsks::using('events.course.view'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    RequireIfMatch::of('courseId'),
]);
Route::post('/taxClasses/{taxClassKey}/taxes', [AddTaxRate::class, '__invoke'])->middleware([
    CheckPermission::partOf('taxClass'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    AnswerStatus::using(201),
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
    AnswerStatus::using(201),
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
Route::get('/discountCodes/{discountCodeId}/claims', [ListDiscountCodeClaims::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'discountCodeClaim'),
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
Route::delete('/discountCodeClaims/{discountCodeClaimId}', [ReleaseDiscountCodeClaim::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
Route::post('/quotePrice', [QuotePrice::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('events.eventRegistration.mine.create'),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::CodeRefused, RefusalCode::CurrencyRefused, RefusalCode::PriceUnavailable),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
