<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PaymentReports;

use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\PaymentReports\PaymentReportsDisputeNote;
use App\Models\PaymentReports\Dispute;
use App\Services\PaymentReports\DisputeNotesInclude;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the notes admins wrote on a payer's dispute of a charge (PAY-11), the oldest first: what each wrote, when,
 * and the admin or the integration key that wrote it. The dispute's read gives the first page as an include, and
 * an admin's page of the dispute goes on from its cursor.
 */
final readonly class ListDisputeNotes
{
    /**
     * @param  DisputeNotesInclude  $notes  The notes, paged as the dispute's include pages them.
     */
    public function __construct(private DisputeNotesInclude $notes) {}

    /**
     * One page of the notes.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Dispute  $disputeId  The dispute the path named.
     * @return Page<PaymentReportsDisputeNote>|Refusal A refusal with code `permissionMissing` naming the permission that shows the
     *                                                 admin class of the dispute's payer, since a note names the admin who wrote it, to a caller not shown it, or `invalidArgument` for a cursor this
     *                                                 list did not give.
     */
    public function __invoke(PagedListRequest $request, Dispute $disputeId): Page|Refusal
    {
        if (! $this->notes->shows($disputeId, Caller::of($request))) {
            return RecordPermissions::notPermitted($request, VisibilityClass::Admin);
        }

        return $this->notes->page($disputeId, $request->page());
    }
}
