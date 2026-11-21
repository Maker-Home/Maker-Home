<?php

/*
 * The operations of the tools tag (docs/design.md ACC-29, ACC-12, R598, D284): the tools that access is
 * controlled to, each in one area or in none, the mark that takes one out of service, what each
 * requires (CERT-2) and its line for each age band (AGE-4). An area's steward keeps those of their own area and of every area inside it, and a
 * member in good standing reads them with what each would take them to use. Loaded under /api/v1 in the
 * api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Tools\ChangeTool;
use App\Http\Controllers\Api\Tools\CreateTool;
use App\Http\Controllers\Api\Tools\ListTools;
use App\Http\Controllers\Api\Tools\ReadTool;
use App\Http\Controllers\Api\Tools\RetireTool;
use App\Http\Controllers\Api\Tools\ReturnToolToService;
use App\Http\Controllers\Api\Tools\SetToolAgeLines;
use App\Http\Controllers\Api\Tools\SetToolRequirements;
use App\Http\Controllers\Api\Tools\TakeToolOutOfService;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

$rest = [
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];
$manage = [CheckPermission::using(Permission::AccessToolManage), ...$rest];
$mark = [CheckPermission::using(Permission::AccessOutOfServiceMark), ...$rest];
// Returning one to service asks a standing reauthentication; taking one out asks none (SEC-59).
$return = [
    CheckPermission::using(Permission::AccessOutOfServiceMark),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/tools', [ListTools::class, '__invoke'])->middleware([CheckPermission::eachRecord(Permission::AccessToolView), ...$rest]);
Route::post('/tools', [CreateTool::class, '__invoke'])->middleware([
    CheckPermission::eachRecord(Permission::AccessToolManage),
    ...$rest,
    DeclareRefusals::using(RefusalCode::UnknownReference),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/tools/{toolId}', [ReadTool::class, '__invoke'])->middleware([CheckPermission::using(Permission::AccessToolView), ...$rest]);
Route::patch('/tools/{toolId}', [ChangeTool::class, '__invoke'])->middleware([...$manage, DeclareRefusals::using(RefusalCode::UnknownReference), RequireIfMatch::of('toolId')]);
Route::delete('/tools/{toolId}', [RetireTool::class, '__invoke'])->middleware([...$manage, DeclareRefusals::using(RefusalCode::StillInUse), RequireIfMatch::of('toolId')]);
Route::put('/tools/{toolId}/outOfServiceMark', [TakeToolOutOfService::class, '__invoke'])->middleware([...$mark, DeclareRefusals::using(RefusalCode::Unavailable), RequireIfMatch::of('toolId')]);
Route::delete('/tools/{toolId}/outOfServiceMark', [ReturnToolToService::class, '__invoke'])->middleware([...$return, RequireIfMatch::of('toolId')]);
Route::put('/tools/{toolId}/requirements', [SetToolRequirements::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::AccessToolManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    RequireIfMatch::of('toolId'),
]);
Route::put('/tools/{toolId}/ageLines', [SetToolAgeLines::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::AccessToolManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AgeBandUnknown, RefusalCode::Unavailable),
    RequireIfMatch::of('toolId'),
]);
