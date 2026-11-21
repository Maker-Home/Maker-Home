<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Billing\BilledThing;
use App\Contracts\Billing\DueItemSource;
use App\Enums\Items\RecurringItemState;
use App\Enums\Memberships\MembershipBiller;
use App\Models\Items\Item;
use App\Models\Items\RecurringItem;
use App\Models\Items\UnitRelease;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\Items\RecurringItemView;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Memberships\MembershipFacts;
use Illuminate\Database\Eloquent\Builder;

/**
 * The recurring items as the billing schedule asks them (docs/design.md SVC-3, SVC-5, PAY-18, PAY-33,
 * MIG-14): the one source of the types of line `itemTerm` and `donation`, each recurring item's lines of
 * its own type. A recurring item falls due on the day after its last paid day, and stays due within its
 * item's grace, so a day the schedule missed is picked up; it is billed for one whole term counted from the
 * day its terms are counted from, at its amount: the amount the giver chose, or its price as it stands. A
 * recurring donation's terms are counted from the day it was first given, so it is charged on that day
 * each month (PAY-18); every other's from its account's billing day (PAY-33). A recurring item stands on
 * its own (SVC-5): it falls due whatever the standing of its holder's or its payer's membership, or where
 * none covers them. Left out: a recurring item whose take was undone, whose ending was asked for or whose
 * unit was found empty; one billed by another system than the biller asked about; and one with a line not
 * yet paid in full, so a renewal raised and not yet paid is not raised again. It writes nothing.
 *
 * A holding of an item with numbered units billed here is left out where it is included, where its holder
 * has room under the item's included units that day, or where it waits for its holder's renewal due that
 * day to be paid (SVC-11), as {@see IncludedUnits::leftOutOfBilling()} answers: its
 * next term is covered under the row by {@see IncludedTerms}, so the schedule and that job never bill and
 * cover the same term, whichever runs first. An included holding is never billed: it runs to the end of
 * its last term, then its item's grace, and then it expires.
 */
final readonly class RecurringItemDues implements DueItemSource
{
    /**
     * @param  RecurringItemReader  $reader  The holdings read whole.
     * @param  LedgerReader  $ledger  The lines of a holding not yet paid in full.
     * @param  IncludedUnits  $included  Whether a holding is included, or its holder has room.
     */
    public function __construct(
        private RecurringItemReader $reader,
        private LedgerReader $ledger,
        private IncludedUnits $included,
    ) {}

    /**
     * The payers with a holding due on a day.
     *
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  MembershipBiller  $biller  Who bills the holdings asked about.
     * @return list<string>
     */
    #[\Override]
    public function payersDue(string $onDay, MembershipBiller $biller): array
    {
        $payers = [];
        foreach ($this->due($this->running()->where('billed_by', $biller->value), $onDay, $biller) as $view) {
            $payers[$view->payer->public_id] = true;
        }

        return array_keys($payers);
    }

    /**
     * What of a payer's holdings falls due on a day.
     *
     * @param  string  $payerPersonId  The payer's public id.
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  MembershipBiller  $biller  Who bills the holdings asked about.
     * @return list<DueItem>
     */
    #[\Override]
    public function itemsDue(string $payerPersonId, string $onDay, MembershipBiller $biller): array
    {
        $payer = Person::query()->where('public_id', $payerPersonId)->first();
        if ($payer === null) {
            return [];
        }
        $items = [];
        foreach ($this->due($this->running()->where('billed_by', $biller->value)->where('payer_person_id', $payer->id), $onDay, $biller) as $view) {
            $from = (string) $view->facts->nextDueOn();
            $term = new Term(new BillingDay($view->holding->counted_from), $view->term->recurringTerm(), $from);
            $items[] = new DueItem($view->lineType(), $view->holding->public_id, $view->words(), $view->amount(), new LineTerm($from, $term->lastDay), $view->item->donation ? null : $view->item->tax_class_key);
        }

        return $items;
    }

    /**
     * Every holding a payer pays for that has not ended, for the account page.
     *
     * @param  string  $payerPersonId  The payer's public id.
     * @param  string  $onDay  The day, `Y-m-d`.
     * @return list<BilledThing>
     */
    #[\Override]
    public function billedThings(string $payerPersonId, string $onDay): array
    {
        $payer = Person::query()->where('public_id', $payerPersonId)->first();
        if ($payer === null) {
            return [];
        }
        $things = [];
        foreach ($this->views($this->held()->where('payer_person_id', $payer->id)) as $view) {
            $state = $view->stateOn($onDay);
            if ($state === RecurringItemState::Ended) {
                continue;
            }
            $paidThrough = $view->facts->paidThrough;
            $nextDueOn = $this->included->isIncluded($view) ? null : $view->facts->nextDueOn();
            $things[] = new BilledThing(
                $view->lineType(),
                $view->holding->public_id,
                $view->words(),
                $paidThrough === null ? null : new LineTerm(min($view->holding->started_on, $paidThrough), $paidThrough),
                self::stateWords($state, $view->holding->ending_asked_at !== null),
                $paidThrough,
                $nextDueOn,
                $nextDueOn,
            );
        }

        return $things;
    }

    /**
     * The holdings billed here of items with numbered units that may still renew and fall due on a day,
     * within their item's grace, with no line still open, whether or not they are included or their holder
     * has room: those whose next term {@see IncludedTerms} may cover, the oldest first.
     *
     * @param  string  $onDay  The day, `Y-m-d`.
     * @return list<RecurringItemView>
     */
    public function fallingDueOfNumbered(string $onDay): array
    {
        return $this->fallingDue($this->running()->where('billed_by', MembershipBiller::Here->value)->whereIn('item_id', Item::query()->where('numbered', true)->select('id')), $onDay);
    }

    /**
     * The holdings of a query that the schedule bills on a day: those that fall due, less, for the
     * holdings billed here, those left to their included units.
     *
     * @param  Builder<RecurringItem>  $query  The holdings asked about.
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  MembershipBiller  $biller  Who bills the holdings asked about.
     * @return list<RecurringItemView>
     */
    private function due(Builder $query, string $onDay, MembershipBiller $biller): array
    {
        $due = $this->fallingDue($query, $onDay);
        if ($biller !== MembershipBiller::Here) {
            return $due;
        }

        return array_values(array_filter($due, fn (RecurringItemView $view): bool => ! $this->included->leftOutOfBilling($view, $onDay)));
    }

    /**
     * The holdings of a query that fall due on a day, within their item's grace, with no line still open.
     *
     * @param  Builder<RecurringItem>  $query  The holdings asked about.
     * @param  string  $onDay  The day, `Y-m-d`.
     * @return list<RecurringItemView>
     */
    private function fallingDue(Builder $query, string $onDay): array
    {
        $due = [];
        foreach ($this->views($query) as $view) {
            $next = $view->facts->nextDueOn();
            if ($next === null || $next > $onDay || MembershipFacts::addDays($next, $view->facts->graceDays) < $onDay) {
                continue;
            }
            if ($this->ledger->openLinesFor($view->lineType(), $view->holding->public_id) !== []) {
                continue;
            }
            $due[] = $view;
        }

        return $due;
    }

    /**
     * The holdings of a query read whole, the oldest first.
     *
     * @param  Builder<RecurringItem>  $query  The holdings.
     * @return list<RecurringItemView>
     */
    private function views(Builder $query): array
    {
        $views = [];
        foreach ($query->orderBy('id')->get()->chunk(200) as $chunk) {
            /** @var list<RecurringItem> $holdings */
            $holdings = array_values($chunk->all());
            $views = [...$views, ...$this->reader->views($holdings)];
        }

        return $views;
    }

    /**
     * The holdings that may still renew: not undone, not asked to end, their unit not found empty.
     *
     * @return Builder<RecurringItem>
     */
    private function running(): Builder
    {
        return $this->held()->whereNull('ending_asked_at');
    }

    /**
     * The holdings not undone whose unit was not found empty.
     *
     * @return Builder<RecurringItem>
     */
    private function held(): Builder
    {
        return RecurringItem::query()->whereNull('undone_at')->whereNotIn('id', UnitRelease::query()->select('recurring_item_id'));
    }

    /**
     * How a holding stands, in words for its payer.
     *
     * @param  RecurringItemState  $state  Where it stands.
     * @param  bool  $ending  Whether ending it was asked for.
     */
    private static function stateWords(RecurringItemState $state, bool $ending): string
    {
        return match ($state) {
            RecurringItemState::Active => $ending ? 'ending' : 'active',
            RecurringItemState::Grace => 'in grace period',
            RecurringItemState::Expired => 'expired',
            RecurringItemState::Ended => 'ended',
        };
    }
}
