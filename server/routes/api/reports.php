<?php

/*
 * The operations of the reports tag (docs/design.md REP-1 to REP-9, ADM-1): the catalogue of reports,
 * running one for any day or period, reading and exporting a run, saved views and schedules. Loaded under
 * /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Reports\ChangeSavedView;
use App\Http\Controllers\Api\Reports\CreateReportSchedule;
use App\Http\Controllers\Api\Reports\CreateSavedView;
use App\Http\Controllers\Api\Reports\ExportPersonalReportRun;
use App\Http\Controllers\Api\Reports\ExportReportRun;
use App\Http\Controllers\Api\Reports\ListReports;
use App\Http\Controllers\Api\Reports\ListReportSchedules;
use App\Http\Controllers\Api\Reports\ListSavedViews;
use App\Http\Controllers\Api\Reports\ReadReport;
use App\Http\Controllers\Api\Reports\ReadReportRun;
use App\Http\Controllers\Api\Reports\RemoveReportSchedule;
use App\Http\Controllers\Api\Reports\RemoveSavedView;
use App\Http\Controllers\Api\Reports\RunReport;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

// Roles alone give these, to an admin or a key.
$admin = static fn (Permission $permission, Reauthentication $reauthentication = Reauthentication::None): array => [
    CheckPermission::using($permission),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using($reauthentication),
    CheckScope::using(TokenScope::Everything),
];
// A person's own saved views, which `own` alone gives.
$ownViews = static fn (bool $pathNamesView): array => [
    $pathNamesView ? CheckPermission::using(Permission::ReportsSavedViewOwn) : CheckPermission::ownRecords(Permission::ReportsSavedViewOwn),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/reports', [ListReports::class, '__invoke'])->middleware($admin(Permission::ReportsReportRun));
Route::get('/reports/{reportKey}', [ReadReport::class, '__invoke'])->middleware([
    ...$admin(Permission::ReportsReportRun),
    DeclareRefusals::using(RefusalCode::ExportPermissionNeeded),
]);
Route::post('/reports/{reportKey}/runs', [RunReport::class, '__invoke'])->middleware([
    ...$admin(Permission::ReportsReportRun),
    DeclareRefusals::using(RefusalCode::ExportPermissionNeeded),
    // A light report's run is done when it is answered; a heavy one's is read later (REP-8).
    AnswerStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::get('/reportRuns/{reportRunId}', [ReadReportRun::class, '__invoke'])->middleware([
    ...$admin(Permission::ReportsReportRun),
    DeclareRefusals::using(RefusalCode::ExportPermissionNeeded),
]);
Route::post('/reportRuns/{reportRunId}/exports', [ExportReportRun::class, '__invoke'])->middleware([
    ...$admin(Permission::ReportsReportRun),
    DeclareRefusals::using(RefusalCode::ExportPermissionNeeded, RefusalCode::RunTruncated),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::post('/reportRuns/{reportRunId}/personalExports', [ExportPersonalReportRun::class, '__invoke'])->middleware([
    ...$admin(Permission::ReportsPersonalDataExport, Reauthentication::Recent),
    DeclareRefusals::using(RefusalCode::ExportPermissionNeeded, RefusalCode::RunTruncated),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);

Route::get('/savedViews', [ListSavedViews::class, '__invoke'])->middleware($ownViews(false));
Route::post('/savedViews', [CreateSavedView::class, '__invoke'])->middleware([
    ...$ownViews(false),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::SavedViewNameTaken),
    KeepIdempotency::class,
    // A record made by a person's hand: a repeat without a key would save it twice.
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::patch('/savedViews/{savedViewId}', [ChangeSavedView::class, '__invoke'])->middleware([
    ...$ownViews(true),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::SavedViewNameTaken),
    RequireIfMatch::of('savedViewId'),
]);
Route::delete('/savedViews/{savedViewId}', [RemoveSavedView::class, '__invoke'])->middleware([...$ownViews(true), RequireIfMatch::of('savedViewId')]);

Route::get('/reportSchedules', [ListReportSchedules::class, '__invoke'])->middleware($admin(Permission::ReportsScheduleManage));
Route::post('/reportSchedules', [CreateReportSchedule::class, '__invoke'])->middleware([
    ...$admin(Permission::ReportsScheduleManage, Reauthentication::Recent),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::ExportPermissionNeeded, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A record made by a person's hand: a repeat without a key would schedule it twice.
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::delete('/reportSchedules/{reportScheduleId}', [RemoveReportSchedule::class, '__invoke'])->middleware([...$admin(Permission::ReportsScheduleManage), RequireIfMatch::of('reportScheduleId')]);
