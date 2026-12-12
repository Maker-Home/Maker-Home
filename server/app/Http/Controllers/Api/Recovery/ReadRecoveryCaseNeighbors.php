<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\Recovery\ReadRecoveryCaseNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Http\Resources\Reference;
use App\Models\Recovery\RecoveryCase;
use App\Services\Ledger\PayerListVisibility;
use App\Services\Lists\DayRanges;
use App\Services\Recovery\RecoveryCaseListing;
use App\Services\Recovery\RecoveryReader;
use App\Support\Api\Caller;
use App\Support\Recovery\RecoveryCaseView;
use App\Support\Refusal;

/**
 * Read where a case of a failed payment stands in the list of cases across people (docs/design.md ADM-1,
 * PAY-35): the cases before and after it under the list's own filters, the oldest first, its place and the
 * total, so that a case's page can step through the payments board it was opened from. Each neighbor is named
 * by what the list's row shows of it: its payer's name and what is affected, as `<their name>, <what its first
 * line says>`. The list is worked out afresh and nothing is kept.
 *
 * It is read as the list is, from the one query both call ({@see RecoveryCaseListing::neighbors()}): under the
 * list's permission, and only to a caller the list is given, who sees the money and the name of every payer
 * ({@see PayerListVisibility}); any other is refused in the list's words and counted as the list counts it. A case
 * whose payer the caller may not be given is refused before anything of the list is read, as reading the case
 * refuses it and as an id that names nothing is (R129). A case the filters do not keep now holds its place.
 */
final readonly class ReadRecoveryCaseNeighbors
{
    /**
     * @param  RecoveryCaseListing  $listing  The list.
     * @param  RecoveryReader  $reader  A case as the list's row reads it.
     * @param  PayerListVisibility  $visibility  Whether the caller may be given every payer's cases.
     * @param  DayRanges  $ranges  Resolves a preset of days.
     */
    public function __construct(
        private RecoveryCaseListing $listing,
        private RecoveryReader $reader,
        private PayerListVisibility $visibility,
        private DayRanges $ranges,
    ) {}

    /**
     * The case's place.
     *
     * @param  ReadRecoveryCaseNeighborsRequest  $request  The list's filters.
     * @param  RecoveryCase  $recoveryCaseId  The case the path named.
     * @return ListNeighbors|Refusal A refusal with code `permissionMissing` for a caller who may not see the
     *                               money and the name of every payer, or `secondFactorNeeded` where only
     *                               their roles would let them and those powers are not live.
     */
    public function __invoke(ReadRecoveryCaseNeighborsRequest $request, RecoveryCase $recoveryCaseId): ListNeighbors|Refusal
    {
        $refused = $this->visibility->refusal(Caller::of($request), $request->query->has('contacted') ? [VisibilityClass::Admin] : []);
        if ($refused !== null) {
            return $refused;
        }
        $neighbors = $this->listing->neighbors($request->filter($this->ranges), $recoveryCaseId);
        // The two neighbors are read as the list's rows are, together.
        $views = [];
        foreach ($this->reader->viewsOf(array_values(array_filter([$neighbors->previous, $neighbors->next]))) as $view) {
            $views[$view->case->id] = $view;
        }

        return ListNeighbors::of($neighbors->map(fn (RecoveryCase $case): ListNeighbor => new ListNeighbor($case->publicId(), self::name($views[$case->id]))));
    }

    /**
     * What the list's row shows of a case, in a few words: its payer's name and what is affected.
     *
     * @param  RecoveryCaseView  $view  The case as read.
     */
    private static function name(RecoveryCaseView $view): string
    {
        return Reference::of($view->payer)->name.', '.$view->words;
    }
}
