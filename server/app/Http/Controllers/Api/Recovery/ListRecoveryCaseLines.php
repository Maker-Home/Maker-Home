<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Recovery\RecoveryCaseLine;
use App\Models\Recovery\RecoveryCase;
use App\Services\Recovery\RecoveryCaseLinesInclude;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the invoice lines a case of a failed payment is open for (PAY-22, PAY-24), in the order they were added:
 * each line's invoice, what it says and what it still owes. The case's read gives the first page as an include,
 * and an admin's page of the case and the page a case's link opens go on from its cursor, the link's page to pay
 * every invoice the case names.
 */
final readonly class ListRecoveryCaseLines
{
    /**
     * @param  RecoveryCaseLinesInclude  $lines  The lines, paged as the case's include pages them.
     */
    public function __construct(private RecoveryCaseLinesInclude $lines) {}

    /**
     * One page of the lines.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  RecoveryCase  $recoveryCaseId  The case the path named.
     * @return Page<RecoveryCaseLine>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, RecoveryCase $recoveryCaseId): Page|Refusal
    {
        return $this->lines->page($recoveryCaseId, $request->page());
    }
}
