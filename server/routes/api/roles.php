<?php

/*
 * The operations of the roles tag (`docs/reference/permissions.md`, PRM-1 to PRM-8): the catalogue of
 * permissions and who holds each, the roles, the roles given to people, and what a person may do.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Roles\ChangeRole;
use App\Http\Controllers\Api\Roles\ChangeRoleGrant;
use App\Http\Controllers\Api\Roles\CreateRole;
use App\Http\Controllers\Api\Roles\EndRoleGrant;
use App\Http\Controllers\Api\Roles\GrantRole;
use App\Http\Controllers\Api\Roles\ListPermissionHolders;
use App\Http\Controllers\Api\Roles\ListPermissions;
use App\Http\Controllers\Api\Roles\ListPersonPermissions;
use App\Http\Controllers\Api\Roles\ListRoleGrants;
use App\Http\Controllers\Api\Roles\ListRoles;
use App\Http\Controllers\Api\Roles\PreviewRoleNeeds;
use App\Http\Controllers\Api\Roles\ReadRole;
use App\Http\Controllers\Api\Roles\ReadRoleNeighbors;
use App\Http\Controllers\Api\Roles\RetireRole;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

Route::get('/permissions', [ListPermissions::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'role'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/permissions/{permissionKey}/holders', [ListPermissionHolders::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'role'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/roles', [ListRoles::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/roles', [CreateRole::class, '__invoke'])->middleware([
    CheckPermission::allPermissions(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    SetResponseStatus::using(201),
    KeepIdempotency::class,
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/roles/{roleId}', [ReadRole::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A role's place in the list of roles, read as the list is, under its permission: the list takes no filter (ADM-1).
Route::get('/roles/{roleId}/neighbors', [ReadRoleNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'role'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::patch('/roles/{roleId}', [ChangeRole::class, '__invoke'])->middleware([
    CheckPermission::allPermissions(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::LastSystemAdmin, RefusalCode::OwnRoles, RefusalCode::RoleHasAllPermissions, RefusalCode::UnknownReference),
    RequireIfMatch::of('roleId'),
]);
Route::post('/roles/{roleId}/previewNeeds', [PreviewRoleNeeds::class, '__invoke'])->middleware([
    CheckPermission::allPermissions(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::delete('/roles/{roleId}', [RetireRole::class, '__invoke'])->middleware([
    CheckPermission::allPermissions(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::RoleStillHeld, RefusalCode::NoticesGoToRole),
    RequireIfMatch::of('roleId'),
]);
Route::get('/roleGrants', [ListRoleGrants::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'role'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/people/{personId}/roleGrants', [GrantRole::class, '__invoke'])->middleware([
    CheckPermission::allPermissions(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::OwnRoles, RefusalCode::UnknownReference, RefusalCode::RoleAlreadyHeld, RefusalCode::LimitNotAllowed, RefusalCode::Unavailable),
    SetResponseStatus::using(201),
    KeepIdempotency::class,
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::patch('/people/{personId}/roleGrants/{roleGrantId}', [ChangeRoleGrant::class, '__invoke'])->middleware([
    CheckPermission::allPermissions(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::LastSystemAdmin, RefusalCode::OwnRoles, RefusalCode::LimitNotAllowed, RefusalCode::UnknownReference, RefusalCode::RoleAlreadyHeld),
    RequireIfMatch::of('roleGrantId'),
]);
Route::delete('/people/{personId}/roleGrants/{roleGrantId}', [EndRoleGrant::class, '__invoke'])->middleware([
    CheckPermission::allPermissions(addressesPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::LastSystemAdmin, RefusalCode::OwnRoles),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
Route::get('/people/{personId}/permissions', [ListPersonPermissions::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'role', alsoFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
