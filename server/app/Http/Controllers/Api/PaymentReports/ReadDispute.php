<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PaymentReports;

use App\Http\Requests\PaymentReports\ReadDisputeRequest;
use App\Http\Resources\PaymentReports\PaymentReportsDispute;
use App\Models\PaymentReports\Dispute;
use App\Services\Includes\IncludeReader;
use App\Services\PaymentReports\Disputes;
use App\Support\Api\Caller;

/**
 * Read one dispute (PAY-11): the charge and payment it is about, where it stands and every report of it. It names
 * its payer whole, so a payer the caller may not be given is refused, as an id that names nothing is (SEC-10).
 *
 * A caller names in `include` what to give beside it (API-25): its notes, the first page of listDisputeNotes, which
 * name admins, so are given only to a caller who sees the admin class of that payer. The answer then carries
 * `included`, `includable` and `includeWaiting`; without `include` the dispute alone is answered.
 */
final readonly class ReadDispute
{
    /**
     * @param  Disputes  $disputes  The dispute as read.
     * @param  IncludeReader  $includes  Gives the includes named.
     */
    public function __construct(
        private Disputes $disputes,
        private IncludeReader $includes,
    ) {}

    /**
     * The dispute.
     *
     * @param  ReadDisputeRequest  $request  The includes named, and the caller.
     * @param  Dispute  $disputeId  The dispute the path named.
     */
    public function __invoke(ReadDisputeRequest $request, Dispute $disputeId): PaymentReportsDispute
    {
        $answer = PaymentReportsDispute::of($this->disputes->view($disputeId));

        return $request->sentInclude() ? $answer->withIncluded($this->includes->read(Caller::of($request), $disputeId, $disputeId->publicId(), $request->includes())) : $answer;
    }
}
