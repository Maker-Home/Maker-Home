<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Messages\MessageRecord;
use App\Models\Recovery\RecoveryCase;
use App\Services\Recovery\RecoveryCaseMessages;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the messages sent about a case of a failed payment (docs/design.md PAY-26, MSG-8, R172), the newest
 * first: the steps of its sequences, the reminders admins sent and the final notice before grace ends, to
 * the payer and to everyone else on the plan, each with its channel, when it was sent and its delivery
 * state. Whether a message was read is not known; the case says when its link was last opened. An admin's
 * page of the case shows the first page beside the case, and this list goes on from its cursor.
 */
final readonly class ListRecoveryCaseMessages
{
    /**
     * @param  RecoveryCaseMessages  $messages  The messages.
     */
    public function __construct(private RecoveryCaseMessages $messages) {}

    /**
     * One page of the messages.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  RecoveryCase  $recoveryCaseId  The case the path named.
     * @return Page<MessageRecord>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, RecoveryCase $recoveryCaseId): Page|Refusal
    {
        return $this->messages->page($recoveryCaseId, $request->page(), Caller::of($request));
    }
}
