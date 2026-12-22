<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Http\Controllers\Api\Reimbursements\ReadReimbursementRequest;
use App\Http\Resources\Reimbursements\ReimbursementRequest as ReimbursementRequestResource;
use App\Models\Reimbursements\ReimbursementReceipt;
use App\Models\Reimbursements\ReimbursementRequest;
use App\Services\Audit\AuditRecordNames;
use App\Services\Reimbursements\PersonOfReimbursementRequest;
use App\Services\Reimbursements\ReimbursementReceiptPathResolver;
use App\Services\Reimbursements\ReimbursementReceipts;
use App\Services\Reimbursements\ReimbursementRequestNotices;
use App\Services\Reimbursements\ReimbursementRequestPathResolver;
use App\Services\Reimbursements\ReimbursementRequestReader;
use App\Services\Reimbursements\ReimbursementRequestReferenceHolder;
use App\Services\Reimbursements\ReimbursementRequestResources;
use App\Services\Reimbursements\ReimbursementRequests;
use App\Services\Reimbursements\ReimbursementsTaskList;
use App\Services\Reimbursements\SessionReimbursementRequests;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Files\FilePurposes;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\RecordNames;
use App\Support\People\PersonReferenceHolders;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Support\ServiceProvider;

/**
 * Reimbursements (docs/design.md PAY-74 to PAY-78): a person's ask to be paid back against the receipt, answered
 * by the treasurer, paid out by the payment that pays instructors or given as credit on the ledger.
 *
 * It declares the purpose a receipt is kept under, resolves `reimbursementRequestId` with its record's answer and
 * `receiptId`, registers the requests' holder of references to people, names a request in a notice to a role by
 * what it was for, declares the treasurer's task list Reimbursements and the four notices. Its paths name a
 * person, which the people part resolves.
 */
final class ReimbursementsServiceProvider extends ServiceProvider
{
    /**
     * Bind each of the part's stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(PersonOfReimbursementRequest::class);
        $this->app->singleton(ReimbursementReceiptPathResolver::class);
        $this->app->singleton(ReimbursementReceipts::class);
        $this->app->singleton(ReimbursementRequestResources::class);
        $this->app->singleton(ReimbursementRequestPathResolver::class);
        $this->app->singleton(ReimbursementRequestReader::class);
        $this->app->singleton(ReimbursementRequestReferenceHolder::class);
        $this->app->singleton(ReimbursementRequests::class);
        $this->app->singleton(ReimbursementsTaskList::class);
        $this->app->singleton(SessionReimbursementRequests::class);
    }

    /**
     * Register the receipts' purpose, the holder of references to people, the path parameters with the request's
     * answer, the name a notice gives a request, the treasurer's task list and the notices.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A request is named by its amount and its person.
        $recordNames->addNamedBy(ReimbursementRequest::class, $recordNames->withReference(ReimbursementRequest::class, static fn (ReimbursementRequest $request): string => LedgerAmounts::words(new Money($request->amount, $request->currency)), ' for ', 'person_id'));
        $recordNames->addThroughParent(ReimbursementReceipt::class);
        $this->app->make(FilePurposes::class)->declare(ReimbursementReceipts::purpose());
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ReimbursementRequestReferenceHolder::class));
        $this->app->make(PathRecords::class)->register('reimbursementRequestId', fn (): PathRecordResolver => $this->app->make(ReimbursementRequestPathResolver::class));
        $this->app->make(PathRecords::class)->registerResource('reimbursementRequestId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'reimbursementRequestId', ReimbursementRequest::class, ReadReimbursementRequest::class, fn (ReimbursementRequest $request): ReimbursementRequestResource => $this->app->make(ReimbursementRequestResources::class)->one($request)));
        $this->app->make(PathRecords::class)->register('receiptId', fn (): PathRecordResolver => $this->app->make(ReimbursementReceiptPathResolver::class));
        $this->app->make(RecordNames::class)->add('reimbursementRequestId', fn (string $id): ?string => $this->app->make(ReimbursementRequestReader::class)->nameOf($id));
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::Reimbursements, 'Reimbursements', [TaskListKey::Reimbursements->startingRole()], fn (): TaskListReader => $this->app->make(ReimbursementsTaskList::class)));
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (ReimbursementRequestNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
    }
}
