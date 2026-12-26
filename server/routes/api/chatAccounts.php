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
use App\Http\Controllers\Api\ChatAccounts\SetPersonChatAccount;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

// It sets the account at the transport among the ways the person's record lists to reach them, so it takes the person's tag and answers the person.
Route::put('/people/{personId}/chatAccounts/{pluginId}', [SetPersonChatAccount::class, '__invoke'])->middleware([
    CheckPermission::byPath(addressesPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ChatAccountTaken, RefusalCode::ChatTransportOff),
    RequireIfMatch::of('personId'),
]);
Route::delete('/people/{personId}/chatAccounts/{pluginId}', [RemoveChatAccount::class, '__invoke'])->middleware([
    CheckPermission::byPath(addressesPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
