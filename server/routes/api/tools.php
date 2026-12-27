<?php

/*
 * The operations of the tools tag (ACC-29, ACC-12): the tools that access is controlled to, each in one
 * area or in none, the mark that takes one out of service, the certifications each lists (CERT-2), what
 * each requires from the areas it is in (ACC-30) and its line for each age band (AGE-4). An area's steward
 * keeps those of their own area and of every area inside it, and a member in good standing reads them with
 * what each would take them to use.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Tools\ChangeTool;
use App\Http\Controllers\Api\Tools\CreateTool;
use App\Http\Controllers\Api\Tools\ListToolRequirements;
use App\Http\Controllers\Api\Tools\ListTools;
use App\Http\Controllers\Api\Tools\ReadTool;
use App\Http\Controllers\Api\Tools\ReadToolNeighbors;
use App\Http\Controllers\Api\Tools\RetireTool;
use App\Http\Controllers\Api\Tools\ReturnToolToService;
use App\Http\Controllers\Api\Tools\SetToolAgeLines;
use App\Http\Controllers\Api\Tools\SetToolCertifications;
use App\Http\Controllers\Api\Tools\TakeToolOutOfService;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

$rest = [
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];
$manage = [CheckPermission::byPath(), ...$rest];
$mark = [CheckPermission::byPath(), ...$rest];
// Returning one to service asks a standing reauthentication; taking one out asks none (SEC-59).
$return = [
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/tools', [ListTools::class, '__invoke'])->middleware([CheckPermission::byPath(inGoodStanding: true, eachRecord: true), ...$rest]);
Route::post('/tools', [CreateTool::class, '__invoke'])->middleware([
    CheckPermission::byPath(eachRecord: true),
    ...$rest,
    DeclareRefusals::using(RefusalCode::UnknownReference),
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/tools/{toolId}', [ReadTool::class, '__invoke'])->middleware([CheckPermission::byPath(inGoodStanding: true), ...$rest]);
// What a tool requires, read by whoever reads the tool, as its read decides it.
Route::get('/tools/{toolId}/requirements', [ListToolRequirements::class, '__invoke'])->middleware([CheckPermission::byPath(resource: 'tool', inGoodStanding: true), ...$rest]);
Route::get('/tools/{toolId}/neighbors', [ReadToolNeighbors::class, '__invoke'])->middleware([CheckPermission::byPath(resource: 'tool', inGoodStanding: true), ...$rest]);
Route::patch('/tools/{toolId}', [ChangeTool::class, '__invoke'])->middleware([...$manage, DeclareRefusals::using(RefusalCode::UnknownReference), RequireIfMatch::of('toolId')]);
Route::delete('/tools/{toolId}', [RetireTool::class, '__invoke'])->middleware([...$manage, DeclareRefusals::using(RefusalCode::StillInUse), RequireIfMatch::of('toolId')]);
Route::post('/tools/{toolId}/takeOutOfService', [TakeToolOutOfService::class, '__invoke'])->middleware([...$mark, DeclareRefusals::using(RefusalCode::Unavailable), RequireIfMatch::of('toolId')]);
Route::post('/tools/{toolId}/returnToService', [ReturnToolToService::class, '__invoke'])->middleware([...$return, RequireIfMatch::of('toolId')]);
Route::put('/tools/{toolId}/certifications', [SetToolCertifications::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'tool'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    RequireIfMatch::of('toolId'),
]);
Route::put('/tools/{toolId}/ageLines', [SetToolAgeLines::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'tool'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AgeBandUnknown, RefusalCode::Unavailable),
    RequireIfMatch::of('toolId'),
]);
