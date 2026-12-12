<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Enums\WorkingTable;
use App\Jobs\Items\SendRecurringItemNotice;
use App\Models\Items\Item;
use App\Models\Items\RecurringItem;
use App\Services\Audit\WorkingStore;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\Items\RecurringItemView;
use App\Support\Ledger\LineTerm;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * On each due day, an included holding is covered again or not (docs/design.md SVC-11, SVC-4, SVC-3).
 * Each holding billed here of an item with numbered units that may still renew, falls due within its
 * item's grace on the day, and has no line still open, is looked at under its item's row lock, which every
 * take takes first. Where its holder has room under the item's included units, one span is written under
 * the row from its next due day to the day {@see IncludedUnits} gives, announced as renewed, as a paid
 * term is: so a paid holding whose holder now has room is covered from its due day and not billed, and
 * the billing schedule, which leaves it out by the same answer, never bills that term. Where there is no
 * room and the holding is included, its holder is told once, for its last paid day, that it is no longer
 * included, whatever their standing, unless it waits for its holder's renewal
 * ({@see IncludedUnits::waitsForRenewal()}), when nothing is sent and a later run looks again: at the
 * latest the day before its own grace ends, so the notice always goes out before it can expire.
 *
 * Run twice on one day, the second writes nothing: a holding covered has a later next due day. A day it
 * missed is picked up within the grace, from the holding's due day, as the billing schedule picks one up.
 * Which notice of which holding was claimed, for which last paid day, is working state, kept in
 * `item_announcements` as the moment `noLongerIncluded`.
 */
final readonly class IncludedTerms
{
    /** The moment a holding was told it is no longer included. */
    public const string NO_LONGER_INCLUDED = 'noLongerIncluded';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each holding is looked at in. Its default connection is asked at each call.
     * @param  RecurringItemDues  $dues  The holdings that fall due.
     * @param  RecurringItemReader  $reader  A holding read again under the lock.
     * @param  IncludedUnits  $included  The room, and whether a holding is included.
     * @param  RecurringItems  $writer  Writes the span.
     * @param  LedgerReader  $ledger  A line of the holding still open.
     * @param  WorkingStore  $store  Which notices were claimed.
     * @param  Dispatcher  $jobs  Pushes the notice.
     * @param  MembershipDays  $days  The moment now.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private RecurringItemDues $dues,
        private RecurringItemReader $reader,
        private IncludedUnits $included,
        private RecurringItems $writer,
        private LedgerReader $ledger,
        private WorkingStore $store,
        private Dispatcher $jobs,
        private MembershipDays $days,
    ) {}

    /**
     * Cover again each holding due on a day that has room, and tell each included one that has none.
     *
     * @param  string  $day  The day, `Y-m-d` in the organization's time zone.
     * @return int How many holdings were covered in this run.
     */
    public function cover(string $day): int
    {
        $covered = 0;
        foreach ($this->dues->fallingDueOfNumbered($day) as $found) {
            $covered += $this->connections->connection()->transaction(fn (): int => $this->coverOne($found, $day));
        }

        return $covered;
    }

    /**
     * One holding, inside its transaction, under its item's row lock: read again, and covered or told.
     *
     * @param  RecurringItemView  $found  The holding as it was found due.
     * @param  string  $day  The day.
     * @return int One where it was covered, else nought.
     */
    private function coverOne(RecurringItemView $found, string $day): int
    {
        Item::query()->whereKey($found->item->id)->lockForUpdate()->firstOrFail();
        $view = $this->reader->view(RecurringItem::query()->whereKey($found->holding->id)->firstOrFail());
        $next = $view->details->nextDueOn();
        if ($next === null || $next !== $found->details->nextDueOn() || $this->ledger->openLinesFor($view->lineType(), $view->holding->public_id) !== []) {
            return 0;
        }
        $cover = $this->included->roomFor($view->item, $view->holder, $day, $view->holding);
        if ($cover !== null) {
            // An included term may end before its term does, so the next one is the rest of the term it falls in.
            $billingDay = new BillingDay($view->holding->counted_from);
            $term = new Term($billingDay, $view->term->recurringTerm(), $billingDay->onOrBefore($next));
            $this->writer->coverIncluded($view->holding, new LineTerm($next, $cover->endsOn($term->lastDay)), $cover);

            return 1;
        }
        if ($this->included->isIncluded($view) && ! $this->included->waitsForRenewal($view, $day)) {
            $claimed = $this->store->statement(
                WorkingTable::ItemAnnouncements,
                'INSERT INTO item_announcements (recurring_item_id, moment, paid_through, announced_at) VALUES (?, ?, ?, ?) ON CONFLICT DO NOTHING',
                [$view->holding->id, self::NO_LONGER_INCLUDED, $view->details->paidThrough, $this->days->now()->format('Y-m-d H:i:s.uP')],
            );
            if ($claimed > 0) {
                $this->jobs->dispatch(new SendRecurringItemNotice(RecurringItemNotices::NO_LONGER_INCLUDED, $view->holding->public_id));
            }
        }

        return 0;
    }
}
