<?php

/*
 * The operations of the signIn tag on a person's record that the sign-in pages answer (docs/design.md
 * MEM-21, D119, SEC-14, SEC-69): an admin changing another person's sign-in address after checking a photo
 * ID, and setting another person's temporary password. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\CredentialChange;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\SignIn\ChangeSignInAddressForPerson;
use App\Http\Controllers\Api\SignIn\SetTemporaryPassword;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\ChangesCredentials;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

Route::post('/people/{personId}/changeSignInAddress', [ChangeSignInAddressForPerson::class, '__invoke'])->middleware([
    CheckPermission::byPath(addressesPerson: []), AlsoAsks::using('system.globalAdmin'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::RoleHolder, RefusalCode::OwnRecord, RefusalCode::Unavailable),
    KeepIdempotency::class,
    SetResponseStatus::using(202),
    // It changes nothing of the person until the new address is confirmed: it makes an ID check and a request to confirm.
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// The answer is a credential, shown this once: a personal token and a key alone are refused it (PRM-14).
Route::post('/people/{personId}/setTemporaryPassword', [SetTemporaryPassword::class, '__invoke'])->middleware([
    CheckPermission::byPath(addressesPerson: []), AlsoAsks::using('system.globalAdmin'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    ChangesCredentials::using(CredentialChange::Password),
    DeclareRefusals::using(RefusalCode::OwnRecord, RefusalCode::NoSignInAddress, RefusalCode::SystemAdminRecord, RefusalCode::RoleHolder),
    // It depends on nothing the caller was shown, and keeps no answer: a repeat makes a new password and ends the one before.
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
