<?php

/*
 * The operations of the roles tag (docs/design.md section 13.3, PRM-1 to PRM-8): the catalogue of
 * permissions and who holds each, the roles, the roles given to people, and what a person may do.
 * Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Roles\ChangeGivenRole;
use App\Http\Controllers\Api\Roles\ChangeRole;
use App\Http\Controllers\Api\Roles\CreateRole;
use App\Http\Controllers\Api\Roles\EndGivenRole;
use App\Http\Controllers\Api\Roles\GiveRole;
use App\Http\Controllers\Api\Roles\ListGivenRoles;
use App\Http\Controllers\Api\Roles\ListPermissionHolders;
use App\Http\Controllers\Api\Roles\ListPermissions;
use App\Http\Controllers\Api\Roles\ListPersonGivenRoles;
use App\Http\Controllers\Api\Roles\ListPersonPermissions;
use App\Http\Controllers\Api\Roles\ListRoles;
use App\Http\Controllers\Api\Roles\ReadRole;
use App\Http\Controllers\Api\Roles\RetireRole;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

Route::get('/permissions', [ListPermissions::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemRoleView),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/permissions/{permissionKey}/holders', [ListPermissionHolders::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemRoleView),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/roles', [ListRoles::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemRoleView),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/roles', [CreateRole::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemGlobalAdmin),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::Recent),
    CheckScope::using(TokenScope::Everything),
    AnswerStatus::using(201),
]);
Route::get('/roles/{roleId}', [ReadRole::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemRoleView),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::patch('/roles/{roleId}', [ChangeRole::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemGlobalAdmin),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::LastSystemAdmin, RefusalCode::OwnRoles),
]);
Route::delete('/roles/{roleId}', [RetireRole::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemGlobalAdmin),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::RoleStillHeld, RefusalCode::NoticesGoToRole),
]);
Route::get('/givenRoles', [ListGivenRoles::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemRoleView),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/people/{personId}/givenRoles', [ListPersonGivenRoles::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::SystemRoleView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/people/{personId}/givenRoles', [GiveRole::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemGlobalAdmin),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::OwnRoles, RefusalCode::UnknownReference, RefusalCode::RoleAlreadyHeld, RefusalCode::LimitNotAllowed),
    AnswerStatus::using(201),
]);
Route::patch('/people/{personId}/givenRoles/{givenRoleId}', [ChangeGivenRole::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemGlobalAdmin),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::LastSystemAdmin, RefusalCode::OwnRoles, RefusalCode::LimitNotAllowed, RefusalCode::UnknownReference, RefusalCode::RoleAlreadyHeld),
]);
Route::delete('/people/{personId}/givenRoles/{givenRoleId}', [EndGivenRole::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::SystemGlobalAdmin),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::LastSystemAdmin, RefusalCode::OwnRoles),
]);
Route::get('/people/{personId}/permissions', [ListPersonPermissions::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::SystemRoleView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
