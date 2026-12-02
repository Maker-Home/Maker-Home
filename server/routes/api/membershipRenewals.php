<?php

/*
 * The operations of the membership renewals tag (docs/design.md PAY-32, PAY-33, D197): a membership that renews
 * by invoice, and a renewal resumed that a term given back held. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\MembershipRenewals\ClearRenewalByInvoice;
use App\Http\Controllers\Api\MembershipRenewals\ResumeRenewal;
use App\Http\Controllers\Api\MembershipRenewals\SetRenewalByInvoice;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::delete('/memberships/{membershipId}/renewalByInvoice', [ClearRenewalByInvoice::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'membershipRenewal'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('membershipId'),
]);
Route::delete('/memberships/{membershipId}/renewalHold', [ResumeRenewal::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'membershipRenewal'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
    RequireIfMatch::of('membershipId'),
]);
Route::put('/memberships/{membershipId}/renewalByInvoice', [SetRenewalByInvoice::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'membershipRenewal'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('membershipId'),
]);
