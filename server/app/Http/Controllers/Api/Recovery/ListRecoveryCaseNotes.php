<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Recovery\RecoveryCaseNote;
use App\Models\Recovery\RecoveryCase;
use App\Services\Recovery\RecoveryCaseNotesInclude;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the notes admins wrote on a case of a failed payment (docs/design.md PAY-26), the newest first: what
 * each wrote, whether it records a personal contact with the payer, when, and who wrote it, a reference
 * given as every reference to a person is (SEC-10). An admin's page of the case shows the first page beside the case, and
 * this list goes on from its cursor.
 */
final readonly class ListRecoveryCaseNotes
{
    /**
     * @param  RecoveryCaseNotesInclude  $notes  The notes, paged as the case's include pages them.
     */
    public function __construct(private RecoveryCaseNotesInclude $notes) {}

    /**
     * One page of the notes.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  RecoveryCase  $recoveryCaseId  The case the path named.
     * @return Page<RecoveryCaseNote>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, RecoveryCase $recoveryCaseId): Page|Refusal
    {
        return $this->notes->page($recoveryCaseId, $request->page(), Caller::of($request));
    }
}
