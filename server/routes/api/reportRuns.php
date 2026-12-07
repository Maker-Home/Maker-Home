<?php

/*
 * The operations of the report runs tag (docs/design.md REP-2, REP-3, REP-8, REP-9): a report run for any day or
 * period, a run read, and a run's personal data exported. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\ReportRuns\ExportPersonalReportRun;
use App\Http\Controllers\Api\ReportRuns\ReadReportRun;
use App\Http\Controllers\Api\ReportRuns\RunReport;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

// Roles alone give these, to an admin or a key.
$admin = static fn (string $permission, Reauthentication $reauthentication = Reauthentication::None): array => [
    $permission,
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using($reauthentication),
    CheckScope::using(TokenScope::Everything),
];

Route::post('/reports/{reportKey}/runs', [RunReport::class, '__invoke'])->middleware([
    ...$admin(CheckPermission::byPath(resource: 'reportRun')), AlsoAsks::using('access.accessRecord.view', 'events.demand.view', AlsoAsks::builtIn('events.demand.mine.view', Relationship::CourseInstructor), 'events.event.view', 'money.instructorEarning.view', 'money.instructorEarning.mine.view', 'money.instructorPayment.view', 'money.instructorPayment.mine.view', 'members.recurringItem.view', 'members.item.edit', 'money.payment.view', 'members.itemUnit.view', 'money.outsideSale.view', 'money.reconciliation.view', 'money.recoveryCase.view', 'access.toolSession.view', 'access.tool.view', 'members.agreementSignature.view', 'members.agreementSignature.mine.view', 'events.eventRegistration.view', 'members.membership.view', 'system.taskList.view', 'certifications.certificationHolding.view', 'certifications.certificationHolding.mine.view', 'access.area.view', 'access.hardware.view', 'system.auditEntry.view', 'system.role.view', 'system.role.mine.view', 'certifications.certification.view', 'events.courseInstructor.view', 'events.course.view', 'events.course.mine.view', 'system.integrationKey.view', 'money.invoice.view', 'money.paymentMethod.view', 'money.paymentMethod.mine.view', 'members.personList.view', 'members.personList.mine.view', 'members.person.view', 'messages.broadcast.view', 'messages.mailingList.view', 'messages.message.view', 'messages.message.mine.view', 'money.accountingExport.view', 'money.billingRun.view', 'money.taxTable.view', 'system.securityEvent.view', 'system.job.view', 'system.pluginFault.view', 'money.billerSwitch.view'),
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
