<?php

/*
 * The operations of the accounting export (docs/design.md PAY-15, QBO-4, QBO-5, QBO-6, W-150): the postings of
 * records of money to the books, each one's read, Retry and Post again, and the books' ids of a person.
 * Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\AccountingPostings\CreateAccountingPayee;
use App\Http\Controllers\Api\AccountingPostings\ListAccountingBalances;
use App\Http\Controllers\Api\AccountingPostings\ListAccountingPayees;
use App\Http\Controllers\Api\AccountingPostings\ListAccountingPostings;
use App\Http\Controllers\Api\AccountingPostings\ReadAccountingPosting;
use App\Http\Controllers\Api\AccountingPostings\RepostAccountingPosting;
use App\Http\Controllers\Api\AccountingPostings\RetryAccountingPosting;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

Route::get('/accountingPostings', [ListAccountingPostings::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/accountingPostings/{postingId}', [ReadAccountingPosting::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/accountingPostings/{postingId}/retry', [RetryAccountingPosting::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::PostingStateRefused),
    // The plugin finds an earlier try's object by the record's reference, so a second press posts nothing twice.
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::post('/accountingPostings/{postingId}/repost', [RepostAccountingPosting::class, '__invoke'])->middleware([
    CheckPermission::byPath(action: 'retry'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::PostingStateRefused, RefusalCode::AlreadyExists),
    // It posts again only once the books show the object gone, so a second press finds the first's.
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::get('/people/{personId}/accountingPayees', [ListAccountingPayees::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'accountingPosting', addressesPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/people/{personId}/accountingPayees', [CreateAccountingPayee::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'accountingPosting', action: 'retry', addressesPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::TakenByAnother),
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/accountingBalances', [ListAccountingBalances::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'accountingPosting'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
