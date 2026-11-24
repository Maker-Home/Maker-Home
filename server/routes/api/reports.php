<?php

/*
 * The operations of the reports tag (docs/design.md REP-1 to REP-9, ADM-1): the catalogue of reports,
 * running one for any day or period, reading a run, the file of the voting roll and of the accounting
 * export, saved views and schedules. Loaded under
 * /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Reports\ChangeSavedView;
use App\Http\Controllers\Api\Reports\CreateReportSchedule;
use App\Http\Controllers\Api\Reports\CreateSavedView;
use App\Http\Controllers\Api\Reports\ExportPersonalReportRun;
use App\Http\Controllers\Api\Reports\ListReports;
use App\Http\Controllers\Api\Reports\ListReportSchedules;
use App\Http\Controllers\Api\Reports\ListSavedViews;
use App\Http\Controllers\Api\Reports\ReadReport;
use App\Http\Controllers\Api\Reports\ReadReportRun;
use App\Http\Controllers\Api\Reports\RemoveReportSchedule;
use App\Http\Controllers\Api\Reports\RemoveSavedView;
use App\Http\Controllers\Api\Reports\RunReport;
use App\Http\Middleware\AlsoAsks;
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
$admin = static fn (string $permission, Reauthentication $reauthentication = Reauthentication::None): array => [
    $permission,
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using($reauthentication),
    CheckScope::using(TokenScope::Everything),
];
// A person's own saved views, which `own` alone gives.
$ownViews = static fn (string $permission): array => [
    $permission,
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/reports', [ListReports::class, '__invoke'])->middleware($admin(CheckPermission::byPath()));
Route::get('/reports/{reportKey}', [ReadReport::class, '__invoke'])->middleware([
    ...$admin(CheckPermission::byPath()),
    DeclareRefusals::using(RefusalCode::ExportPermissionNeeded),
]);
Route::post('/reports/{reportKey}/runs', [RunReport::class, '__invoke'])->middleware([
    ...$admin(CheckPermission::byPath(resource: 'reportRun')), AlsoAsks::using('access.accessRecord.view', 'events.demand.view', AlsoAsks::builtIn('events.demand.mine.view', Relationship::CourseInstructor), 'events.event.view', 'money.instructorEarning.view', 'money.instructorEarning.mine.view', 'money.instructorPayment.view', 'money.instructorPayment.mine.view', 'members.recurringItem.view', 'members.item.edit', 'money.payment.view', 'members.itemUnit.view', 'money.outsideSale.view', 'money.reconciliation.view', 'money.recoveryCase.view', 'access.toolSession.view', 'access.tool.view', 'members.agreementSignature.view', 'members.agreementSignature.mine.view', 'events.eventRegistration.view', 'members.membership.view', 'system.queue.view', 'certifications.certificationHolding.view', 'certifications.certificationHolding.mine.view', 'access.area.view', 'access.hardware.view', 'system.auditEntry.view', 'system.role.view', 'system.role.mine.view', 'certifications.certification.view', 'events.courseInstructor.view', 'events.course.view', 'events.course.mine.view', 'system.integrationKey.view', 'money.invoice.view', 'money.paymentMethod.view', 'money.paymentMethod.mine.view', 'members.personList.view', 'members.personList.mine.view', 'members.dateOfBirth.view', 'messages.broadcast.view', 'messages.mailingList.view', 'messages.message.view', 'messages.message.mine.view', 'money.accountingExport.view', 'money.billingRun.view', 'money.taxTable.view', 'system.securityEvent.view', 'system.job.view', 'system.pluginFault.view', 'money.billerSwitch.view'),
    DeclareRefusals::using(RefusalCode::ExportPermissionNeeded),
    // A light report's run is done when it is answered; a heavy one's is read later (REP-8).
    AnswerStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::get('/reportRuns/{reportRunId}', [ReadReportRun::class, '__invoke'])->middleware([
    ...$admin(CheckPermission::byPath()),
    DeclareRefusals::using(RefusalCode::ExportPermissionNeeded),
]);
Route::post('/reportRuns/{reportRunId}/exportPersonalData', [ExportPersonalReportRun::class, '__invoke'])->middleware([
    ...$admin(CheckPermission::byPath(), Reauthentication::Recent),
    DeclareRefusals::using(RefusalCode::ExportPermissionNeeded, RefusalCode::RunTruncated),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);

Route::get('/savedViews', [ListSavedViews::class, '__invoke'])->middleware($ownViews(CheckPermission::byPath(onlyFor: [Relationship::Own], ownRecords: true)));
Route::post('/savedViews', [CreateSavedView::class, '__invoke'])->middleware([
    ...$ownViews(CheckPermission::byPath(onlyFor: [Relationship::Own], ownRecords: true)),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::SavedViewNameTaken),
    KeepIdempotency::class,
    // A record made by a person's hand: a repeat without a key would save it twice.
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::patch('/savedViews/{savedViewId}', [ChangeSavedView::class, '__invoke'])->middleware([
    ...$ownViews(CheckPermission::byPath(onlyFor: [Relationship::Own])),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::SavedViewNameTaken),
    RequireIfMatch::of('savedViewId'),
]);
Route::delete('/savedViews/{savedViewId}', [RemoveSavedView::class, '__invoke'])->middleware([...$ownViews(CheckPermission::byPath(onlyFor: [Relationship::Own])), RequireIfMatch::of('savedViewId')]);

Route::get('/reportSchedules', [ListReportSchedules::class, '__invoke'])->middleware($admin(CheckPermission::byPath()));
Route::post('/reportSchedules', [CreateReportSchedule::class, '__invoke'])->middleware([
    ...$admin(CheckPermission::byPath(), Reauthentication::Recent), AlsoAsks::using('reports.reportRun.exportPersonalData'),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::ExportPermissionNeeded, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A record made by a person's hand: a repeat without a key would schedule it twice.
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::delete('/reportSchedules/{reportScheduleId}', [RemoveReportSchedule::class, '__invoke'])->middleware([...$admin(CheckPermission::byPath()), RequireIfMatch::of('reportScheduleId')]);
