<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\ChangedRecordsListener;
use App\Contracts\EventGround\ClassEnding;
use App\Contracts\EventGround\TimedClasses;
use App\Contracts\PathRecordAnswer;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Http\Controllers\Api\InstructorPay\ReadReimbursementRequest;
use App\Http\Resources\InstructorPay\ReimbursementRequest as ReimbursementRequestAnswer;
use App\Models\InstructorPay\ReimbursementRequest;
use App\Services\InstructorPay\EarningFactsListener;
use App\Services\InstructorPay\EarningFigures;
use App\Services\InstructorPay\EarningsAtSubmission;
use App\Services\InstructorPay\InstructorEarningAnswers;
use App\Services\InstructorPay\InstructorEarningPathResolver;
use App\Services\InstructorPay\InstructorEarningReader;
use App\Services\InstructorPay\InstructorEarningRecordAnswer;
use App\Services\InstructorPay\InstructorEarningReferenceHolder;
use App\Services\InstructorPay\InstructorEarnings;
use App\Services\InstructorPay\InstructorPaymentAnswers;
use App\Services\InstructorPay\InstructorPaymentPathResolver;
use App\Services\InstructorPay\InstructorPaymentReader;
use App\Services\InstructorPay\InstructorPayments;
use App\Services\InstructorPay\InstructorPayTaskList;
use App\Services\InstructorPay\PayArrangementReader;
use App\Services\InstructorPay\PayArrangements;
use App\Services\InstructorPay\PayArrangementTables;
use App\Services\InstructorPay\PayAtSubmission;
use App\Services\InstructorPay\PayShareReferenceHolder;
use App\Services\InstructorPay\PayTimedClasses;
use App\Services\InstructorPay\PersonInstructorPayReader;
use App\Services\InstructorPay\PersonOfReimbursementRequest;
use App\Services\InstructorPay\ReimbursementReceiptPathResolver;
use App\Services\InstructorPay\ReimbursementReceipts;
use App\Services\InstructorPay\ReimbursementRequestAnswers;
use App\Services\InstructorPay\ReimbursementRequestNotices;
use App\Services\InstructorPay\ReimbursementRequestPathResolver;
use App\Services\InstructorPay\ReimbursementRequestReader;
use App\Services\InstructorPay\ReimbursementRequestReferenceHolder;
use App\Services\InstructorPay\ReimbursementRequests;
use App\Services\InstructorPay\Reports\ClassPayReport;
use App\Services\InstructorPay\Reports\InstructorActivityReport;
use App\Services\InstructorPay\Reports\InstructorPaidInYearReport;
use App\Services\InstructorPay\Reports\InstructorPayOwedReport;
use App\Services\InstructorPay\Reports\InstructorPayReportClasses;
use App\Services\InstructorPay\Reports\InstructorPayToCheckReport;
use App\Services\InstructorPay\TaughtEventReader;
use App\Support\Api\LockedRowAnswer;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Audit\ChangedRecordsListeners;
use App\Support\EventGround\ClassEndings;
use App\Support\Files\FilePurposes;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\RecordNames;
use App\Support\People\PersonReferenceHolders;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Support\ServiceProvider;

/**
 * How the instructors of a class are paid (docs/design.md INS-3): the arrangement of a course and of a
 * class, and each instructor's share of a class. A course and a class answer the arrangement in force,
 * and the events part asks it whether a class is timed.
 *
 * It registers its holders of references to people for a merge, keeps what is in force for a class as
 * the registrations part submits its attendance and works out what each instructor earned then, works it
 * out again when a fact it is worked from changes, resolves `instructorEarningId` and
 * `instructorPaymentId`, and declares the treasurer's task list of instructor pay. For reimbursement requests
 * (INS-9 to INS-11) it declares the purpose a receipt is kept under, resolves `reimbursementRequestId` with its
 * record's answer and `receiptId`, registers the requests' holder of references to people, names a request in a
 * notice to a role by its class, and declares the four notices. Its paths name a course and a class, which the
 * events part resolves.
 */
final class InstructorPayServiceProvider extends ServiceProvider
{
    /**
     * Keep one answer to whether the tables are there, and fulfil the events part's contract for whether
     * a class is timed.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(PayArrangementTables::class);
        $this->app->singleton(TimedClasses::class, PayTimedClasses::class);
        $this->app->singleton(ClassPayReport::class);
        $this->app->singleton(EarningFactsListener::class);
        $this->app->singleton(EarningFigures::class);
        $this->app->singleton(EarningsAtSubmission::class);
        $this->app->singleton(InstructorActivityReport::class);
        $this->app->singleton(InstructorEarningAnswers::class);
        $this->app->singleton(InstructorEarningPathResolver::class);
        $this->app->singleton(InstructorEarningReader::class);
        $this->app->singleton(InstructorEarningReferenceHolder::class);
        $this->app->singleton(InstructorEarnings::class);
        $this->app->singleton(InstructorPaidInYearReport::class);
        $this->app->singleton(InstructorPayOwedReport::class);
        $this->app->singleton(InstructorPayReportClasses::class);
        $this->app->singleton(InstructorPayTaskList::class);
        $this->app->singleton(InstructorPayToCheckReport::class);
        $this->app->singleton(InstructorPaymentAnswers::class);
        $this->app->singleton(InstructorPaymentPathResolver::class);
        $this->app->singleton(InstructorPaymentReader::class);
        $this->app->singleton(InstructorPayments::class);
        $this->app->singleton(PayArrangementReader::class);
        $this->app->singleton(PayArrangements::class);
        $this->app->singleton(PayAtSubmission::class);
        $this->app->singleton(PayShareReferenceHolder::class);
        $this->app->singleton(PayTimedClasses::class);
        $this->app->singleton(PersonInstructorPayReader::class);
        $this->app->singleton(PersonOfReimbursementRequest::class);
        $this->app->singleton(ReimbursementReceiptPathResolver::class);
        $this->app->singleton(ReimbursementReceipts::class);
        $this->app->singleton(ReimbursementRequestAnswers::class);
        $this->app->singleton(ReimbursementRequestPathResolver::class);
        $this->app->singleton(ReimbursementRequestReader::class);
        $this->app->singleton(ReimbursementRequestReferenceHolder::class);
        $this->app->singleton(ReimbursementRequests::class);
        $this->app->singleton(TaughtEventReader::class);
        $this->app->singleton(InstructorEarningRecordAnswer::class);
    }

    /**
     * Register the part's holders of references to people, what it keeps and works out as a class ends (the
     * arrangement kept first, the class times' stops next, the earnings last), its path parameter with its record's answer, its
     * listener to changed records and the treasurer's task list.
     */
    public function boot(): void
    {
        $this->app->make(ClassEndings::class)->register(fn (): ClassEnding => $this->app->make(PayAtSubmission::class));
        $this->app->make(ClassEndings::class)->registerLast(fn (): ClassEnding => $this->app->make(EarningsAtSubmission::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(PayShareReferenceHolder::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(InstructorEarningReferenceHolder::class));
        $this->app->make(PathRecords::class)->register('instructorEarningId', fn (): PathRecordResolver => $this->app->make(InstructorEarningPathResolver::class));
        $this->app->make(PathRecords::class)->registerAnswer(InstructorEarningRecordAnswer::PARAMETER, fn (): PathRecordAnswer => $this->app->make(InstructorEarningRecordAnswer::class));
        $this->app->make(PathRecords::class)->register('instructorPaymentId', fn (): PathRecordResolver => $this->app->make(InstructorPaymentPathResolver::class));
        $this->app->make(ChangedRecordsListeners::class)->add(fn (): ChangedRecordsListener => $this->app->make(EarningFactsListener::class));
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::InstructorPay, 'Instructor pay', [TaskListKey::InstructorPay->startingRole()], fn (): TaskListReader => $this->app->make(InstructorPayTaskList::class)));
        $this->app->make(FilePurposes::class)->declare(ReimbursementReceipts::purpose());
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ReimbursementRequestReferenceHolder::class));
        $this->app->make(PathRecords::class)->register('reimbursementRequestId', fn (): PathRecordResolver => $this->app->make(ReimbursementRequestPathResolver::class));
        $this->app->make(PathRecords::class)->registerAnswer('reimbursementRequestId', fn (): PathRecordAnswer => new LockedRowAnswer($this->app->make(ReadPermission::class), 'reimbursementRequestId', ReimbursementRequest::class, ReadReimbursementRequest::class, fn (ReimbursementRequest $request): ReimbursementRequestAnswer => $this->app->make(ReimbursementRequestAnswers::class)->one($request)));
        $this->app->make(PathRecords::class)->register('receiptId', fn (): PathRecordResolver => $this->app->make(ReimbursementReceiptPathResolver::class));
        $this->app->make(RecordNames::class)->add('reimbursementRequestId', fn (string $id): ?string => $this->app->make(ReimbursementRequestReader::class)->classTitleOf($id));
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (ReimbursementRequestNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
    }
}
