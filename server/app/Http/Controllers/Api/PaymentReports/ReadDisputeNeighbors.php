<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PaymentReports;

use App\Http\Requests\PaymentReports\ReadDisputeNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Http\Resources\Reference;
use App\Models\PaymentReports\Dispute;
use App\Services\Ledger\PayerListVisibility;
use App\Services\PaymentReports\Disputes;
use App\Support\Api\Caller;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\PaymentReports\DisputeView;
use App\Support\Refusal;

/**
 * Read where a dispute stands in the list of disputes (docs/design.md ADM-1, PAY-11): the disputes before and
 * after it under the list's own filter, the newest first, its place and the total, so that a dispute's page
 * can step through the list it was opened from. Each neighbor is named by what the list's row shows of it:
 * its payer's name and the amount its newest report named, as `<their name>, $18.00`, or the name alone where
 * no report named one. The list is worked out afresh and nothing is kept.
 *
 * It is read as the list is, from the one query both call ({@see Disputes::neighbors()}): under the list's
 * permission, and only to a caller the list is given, who sees the money and the name of every payer
 * ({@see PayerListVisibility}); any other is refused in the list's words and counted as the list counts it. A
 * dispute whose payer the caller may not be given is refused before anything of the list is read, as reading
 * the dispute refuses it and as an id that names nothing is (R129). A dispute the filter does not keep now
 * holds its place.
 */
final readonly class ReadDisputeNeighbors
{
    /**
     * @param  Disputes  $disputes  The list, and a dispute as the list's row reads it.
     * @param  PayerListVisibility  $visibility  Whether the caller may be given every payer's disputes.
     */
    public function __construct(
        private Disputes $disputes,
        private PayerListVisibility $visibility,
    ) {}

    /**
     * The dispute's place.
     *
     * @param  ReadDisputeNeighborsRequest  $request  The list's filter.
     * @param  Dispute  $disputeId  The dispute the path named.
     * @return ListNeighbors|Refusal A refusal with code `permissionMissing` for a caller who may not see the
     *                               money and the name of every payer, or `secondFactorNeeded` where only
     *                               their roles would let them and those powers are not live.
     */
    public function __invoke(ReadDisputeNeighborsRequest $request, Dispute $disputeId): ListNeighbors|Refusal
    {
        $refused = $this->visibility->refusal(Caller::of($request));
        if ($refused !== null) {
            return $refused;
        }
        $neighbors = $this->disputes->neighbors($request->openOnly(), $disputeId);
        // The two neighbors are read as the list's rows are, together.
        $views = [];
        foreach ($this->disputes->views(array_values(array_filter([$neighbors->previous, $neighbors->next]))) as $view) {
            $views[$view->dispute->id] = $view;
        }

        return ListNeighbors::of($neighbors->map(fn (Dispute $dispute): ListNeighbor => new ListNeighbor($dispute->publicId(), self::name($views[$dispute->id]))));
    }

    /**
     * What the list's row shows of a dispute, in a few words: its payer's name, and the amount its newest report
     * named where one did.
     *
     * @param  DisputeView  $view  The dispute as read.
     */
    private static function name(DisputeView $view): string
    {
        $name = Reference::of($view->payer)->name;
        foreach (array_reverse($view->events) as $event) {
            if ($event->amount !== null) {
                return $name.', '.LedgerAmounts::words(new Money($event->amount->amount, $event->amount->currency));
            }
        }

        return $name;
    }
}
