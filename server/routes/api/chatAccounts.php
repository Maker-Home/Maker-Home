<?php

/*
 * The operations of the chat accounts tag (SLK-2): a person's chat account tied and untied.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\ChatAccounts\RemoveChatAccount;
use App\Http\Controllers\Api\ChatAccounts\TieChatAccount;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

Route::post('/people/{personId}/chatAccounts', [TieChatAccount::class, '__invoke'])->middleware([
    CheckPermission::byPath(addressesPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ChatAccountTaken, RefusalCode::ChatTransportOff),
    KeepIdempotency::class,
    // It takes the place of any account tied before, as a member of the person's set of accounts, and answers the account tied.
    RequireIfMatch::none(NoIfMatch::SetMember),
    SetResponseStatus::using(201),
]);
Route::delete('/people/{personId}/chatAccounts/{pluginId}', [RemoveChatAccount::class, '__invoke'])->middleware([
    CheckPermission::byPath(addressesPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
