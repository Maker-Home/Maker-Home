<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\ChangedRecordsListener;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Sessions\SessionEnding;
use App\Contracts\Sessions\TimedSessions;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\InstructorPay\PersonPaymentInclude;
use App\Models\InstructorPay\PersonEarning;
use App\Models\InstructorPay\PersonEarningApproval;
use App\Models\InstructorPay\PersonPayment;
use App\Models\InstructorPay\PersonPaymentLine;
use App\Models\InstructorPay\PersonPaymentVoid;
use App\Models\InstructorPay\ProgramPayArrangement;
use App\Models\InstructorPay\SessionPayArrangement;
use App\Models\InstructorPay\SessionPayShare;
use App\Models\InstructorPay\SubmittedPayArrangement;
use App\Models\InstructorPay\SubmittedPayShare;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Services\InstructorPay\EarningDetailsListener;
use App\Services\InstructorPay\EarningFigures;
use App\Services\InstructorPay\EarningsAtSubmission;
use App\Services\InstructorPay\InstructorPayTaskList;
use App\Services\InstructorPay\PayArrangementReader;
use App\Services\InstructorPay\PayArrangements;
use App\Services\InstructorPay\PayArrangementTables;
use App\Services\InstructorPay\PayAtSubmission;
use App\Services\InstructorPay\PayShareReferenceHolder;
use App\Services\InstructorPay\PayTimedSessions;
use App\Services\InstructorPay\PersonEarningPathResolver;
use App\Services\InstructorPay\PersonEarningReader;
use App\Services\InstructorPay\PersonEarningRecordResource;
use App\Services\InstructorPay\PersonEarningReferenceHolder;
use App\Services\InstructorPay\PersonEarningResources;
use App\Services\InstructorPay\PersonEarnings;
use App\Services\InstructorPay\PersonInstructorPayReader;
use App\Services\InstructorPay\PersonPaymentEarningsInclude;
use App\Services\InstructorPay\PersonPaymentPathResolver;
use App\Services\InstructorPay\PersonPaymentReader;
use App\Services\InstructorPay\PersonPaymentResources;
use App\Services\InstructorPay\PersonPayments;
use App\Services\InstructorPay\Reports\ClassPayReport;
use App\Services\InstructorPay\Reports\InstructorActivityReport;
use App\Services\InstructorPay\Reports\InstructorPaidInYearReport;
use App\Services\InstructorPay\Reports\InstructorPayOwedReport;
use App\Services\InstructorPay\Reports\InstructorPayReportSessions;
use App\Services\InstructorPay\Reports\InstructorPayToCheckReport;
use App\Services\InstructorPay\TaughtSessionReader;
use App\Support\Api\PathRecords;
use App\Support\Audit\ChangedRecordsListeners;
use App\Support\People\PersonReferenceHolders;
use App\Support\Sessions\SessionEndings;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Support\ServiceProvider;

/**
 * How the instructors of a class are paid (INS-3): the arrangement of a program and of a
 * class, and each instructor's share of a class. A program and a class answer the arrangement in force,
 * and the events part asks it whether a class is timed.
 *
 * What is in force for a class is kept as the registrations part submits its attendance, the arrangement
 * first, the class times' stops next and the earnings last, and each instructor's earning is worked out
 * again when a fact it is worked from changes. The task list is the treasurer's. Its paths name a
 * program and a class, which the events part resolves.
 */
final class InstructorPayServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services once, and the events part's answer to whether a class is timed.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(PayArrangementTables::class);
        $this->app->singleton(TimedSessions::class, PayTimedSessions::class);
        $this->app->singleton(ClassPayReport::class);
        $this->app->singleton(EarningDetailsListener::class);
        $this->app->singleton(EarningFigures::class);
        $this->app->singleton(EarningsAtSubmission::class);
        $this->app->singleton(InstructorActivityReport::class);
        $this->app->singleton(PersonEarningResources::class);
        $this->app->singleton(PersonEarningPathResolver::class);
        $this->app->singleton(PersonEarningReader::class);
        $this->app->singleton(PersonEarningReferenceHolder::class);
        $this->app->singleton(PersonEarnings::class);
        $this->app->singleton(InstructorPaidInYearReport::class);
        $this->app->singleton(InstructorPayOwedReport::class);
        $this->app->singleton(InstructorPayReportSessions::class);
        $this->app->singleton(InstructorPayTaskList::class);
        $this->app->singleton(InstructorPayToCheckReport::class);
        $this->app->singleton(PersonPaymentResources::class);
        $this->app->singleton(PersonPaymentEarningsInclude::class);
        $this->app->singleton(PersonPaymentPathResolver::class);
        $this->app->singleton(PersonPaymentReader::class);
        $this->app->singleton(PersonPayments::class);
        $this->app->singleton(PayArrangementReader::class);
        $this->app->singleton(PayArrangements::class);
        $this->app->singleton(PayAtSubmission::class);
        $this->app->singleton(PayShareReferenceHolder::class);
        $this->app->singleton(PayTimedSessions::class);
        $this->app->singleton(PersonInstructorPayReader::class);
        $this->app->singleton(TaughtSessionReader::class);
        $this->app->singleton(PersonEarningRecordResource::class);
    }

    /**
     * Join the registries the part takes part in.
     */
    public function boot(): void
    {
        // The lines a person payment covers, an include of its read (API-25).
        $this->app->make(RecordIncludes::class)->add(PersonPaymentInclude::Earnings, fn (): RecordInclude => $this->app->make(PersonPaymentEarningsInclude::class));
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addNamedBy(PersonEarning::class, $recordNames->joining(PersonEarning::class, 'person_id', ' for ', 'session_id'));
        $recordNames->addNamedBy(SessionPayShare::class, $recordNames->joining(SessionPayShare::class, 'person_id', ' for ', 'session_id'));
        $recordNames->addNamedBy(SubmittedPayShare::class, $recordNames->joining(SubmittedPayShare::class, 'person_id', ' for ', 'session_id'));
        $recordNames->addNamedBy(PersonPayment::class, $recordNames->withReference(PersonPayment::class, static fn (PersonPayment $payment): string => 'Paid '.AuditRecordNames::dayWords($payment->paid_on), ' to ', 'person_id'));
        $recordNames->addThroughParent(PersonEarningApproval::class, PersonPaymentLine::class, PersonPaymentVoid::class, ProgramPayArrangement::class, SessionPayArrangement::class, SubmittedPayArrangement::class);
        $this->app->make(SessionEndings::class)->register(fn (): SessionEnding => $this->app->make(PayAtSubmission::class));
        $this->app->make(SessionEndings::class)->registerLast(fn (): SessionEnding => $this->app->make(EarningsAtSubmission::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(PayShareReferenceHolder::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(PersonEarningReferenceHolder::class));
        $this->app->make(PathRecords::class)->register('personEarningId', fn (): PathRecordResolver => $this->app->make(PersonEarningPathResolver::class));
        $this->app->make(PathRecords::class)->registerResource(PersonEarningRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(PersonEarningRecordResource::class));
        $this->app->make(PathRecords::class)->register('personPaymentId', fn (): PathRecordResolver => $this->app->make(PersonPaymentPathResolver::class));
        $this->app->make(ChangedRecordsListeners::class)->add(fn (): ChangedRecordsListener => $this->app->make(EarningDetailsListener::class));
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::InstructorPay, 'Instructor pay', [TaskListKey::InstructorPay->startingRole()], fn (): TaskListReader => $this->app->make(InstructorPayTaskList::class)));
    }
}
