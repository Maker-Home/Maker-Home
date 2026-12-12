<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Billing\BilledThing;
use App\Contracts\Billing\DueItemSource;
use App\Enums\Items\RecurringItemState;
use App\Enums\Ledger\InvoiceLineType;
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
use App\Support\Memberships\MembershipDetails;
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
     * @param  string  $date  The day, `Y-m-d`.
     * @param  MembershipBiller  $biller  Who bills the holdings asked about.
     * @return list<string>
     */
    #[\Override]
    public function listPayersDue(string $date, MembershipBiller $biller): array
    {
        $payers = [];
        foreach ($this->due($this->running()->where('billed_by', $biller->value), $date, $biller) as $view) {
            $payers[$view->payer->public_id] = true;
        }

        return array_keys($payers);
    }

    /**
     * What of a payer's holdings falls due on a day: what {@see listItemsDueByPayer()} answers for that payer and day.
     *
     * @param  string  $payerPersonId  The payer's public id.
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  MembershipBiller  $biller  Who bills the holdings asked about.
     * @return list<DueItem>
     */
    public function itemsDue(string $payerPersonId, string $onDay, MembershipBiller $biller): array
    {
        return $this->listItemsDueByPayer([$payerPersonId => [$onDay]], $biller)[$payerPersonId][$onDay] ?? [];
    }

    /**
     * What of some payers' holdings falls due on each day asked of each payer: their holdings, and the lines
     * of them still open, each read once for them all. A holding of an item with numbered units billed here
     * is asked of its included units on its own ({@see IncludedUnits::leftOutOfBilling()}).
     *
     * @param  array<string, list<string>>  $daysByPayer  The days asked of each payer, `Y-m-d`, by the payer's public id.
     * @param  MembershipBiller  $biller  Who bills the holdings asked about.
     * @return array<string, array<string, list<DueItem>>> By the payer's public id, then the day; a payer or a day with nothing due is left out.
     */
    #[\Override]
    public function listItemsDueByPayer(array $daysByPayer, MembershipBiller $biller): array
    {
        $payers = $this->payersAmong(array_map(strval(...), array_keys($daysByPayer)));
        if ($payers === []) {
            return [];
        }
        $views = $this->views($this->running()->where('billed_by', $biller->value)->whereIn('payer_person_id', array_keys($payers)));
        $open = $this->openAmong($views);
        $items = [];
        foreach ($views as $view) {
            $payerPersonId = $payers[$view->holding->payer_person_id];
            foreach ($daysByPayer[$payerPersonId] ?? [] as $onDay) {
                if (! $this->dueOn($view, $onDay, $biller, $open)) {
                    continue;
                }
                $from = (string) $view->details->nextDueOn();
                $term = new Term(new BillingDay($view->holding->counted_from), $view->term->recurringTerm(), $from);
                $items[$payerPersonId][$onDay][] = new DueItem($view->lineType(), $view->holding->public_id, $view->words(), $view->amount(), new LineTerm($from, $term->lastDay), $view->item->donation ? null : $view->item->tax_class_key);
            }
        }

        return $items;
    }

    /**
     * Every holding a payer pays for that has not ended, for the account page: what
     * {@see listBilledThingsByPayer()} answers for that payer.
     *
     * @param  string  $payerPersonId  The payer's public id.
     * @param  string  $onDay  The day, `Y-m-d`.
     * @return list<BilledThing>
     */
    public function billedThings(string $payerPersonId, string $onDay): array
    {
        return $this->listBilledThingsByPayer([$payerPersonId], $onDay)[$payerPersonId] ?? [];
    }

    /**
     * Every holding each of some payers pays for that has not ended, for the account page and the renewals
     * expected, their holdings read once for them all.
     *
     * @param  list<string>  $payerPersonIds  The payers' public ids.
     * @param  string  $date  The day, `Y-m-d`.
     * @return array<string, list<BilledThing>> By the payer's public id; a payer with none is left out.
     */
    #[\Override]
    public function listBilledThingsByPayer(array $payerPersonIds, string $date): array
    {
        $payers = $this->payersAmong($payerPersonIds);
        if ($payers === []) {
            return [];
        }
        $things = [];
        foreach ($this->views($this->held()->whereIn('payer_person_id', array_keys($payers))) as $view) {
            $state = $view->stateOn($date);
            if ($state === RecurringItemState::Ended) {
                continue;
            }
            $paidThrough = $view->details->paidThrough;
            $nextDueOn = $this->included->isIncluded($view) ? null : $view->details->nextDueOn();
            $things[$payers[$view->holding->payer_person_id]][] = new BilledThing(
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
        $views = $this->views($query);
        $open = $this->openAmong($views);

        return array_values(array_filter($views, fn (RecurringItemView $view): bool => $this->dueOn($view, $onDay, $biller, $open)));
    }

    /**
     * Whether the schedule bills a holding on a day: it falls due, and, for a holding billed here, it is
     * not left to its included units.
     *
     * @param  RecurringItemView  $view  The holding.
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  MembershipBiller  $biller  Who bills the holdings asked about.
     * @param  array<string, true>  $open  The public ids of the holdings with a line still open.
     */
    private function dueOn(RecurringItemView $view, string $onDay, MembershipBiller $biller, array $open): bool
    {
        return self::fallsDueOn($view, $onDay, $open) && ($biller !== MembershipBiller::Here || ! $this->included->leftOutOfBilling($view, $onDay));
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
        $views = $this->views($query);
        $open = $this->openAmong($views);

        return array_values(array_filter($views, static fn (RecurringItemView $view): bool => self::fallsDueOn($view, $onDay, $open)));
    }

    /**
     * Whether a holding falls due on a day, within its item's grace, with no line still open.
     *
     * @param  RecurringItemView  $view  The holding.
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  array<string, true>  $open  The public ids of the holdings with a line still open.
     */
    private static function fallsDueOn(RecurringItemView $view, string $onDay, array $open): bool
    {
        $next = $view->details->nextDueOn();
        if ($next === null || $next > $onDay || MembershipDetails::addDays($next, $view->details->graceDays) < $onDay) {
            return false;
        }

        return ! isset($open[$view->holding->public_id]);
    }

    /**
     * Of some holdings, those with a line of their own type still open, read once for each type of line.
     *
     * @param  list<RecurringItemView>  $views  The holdings.
     * @return array<string, true> By the holding's public id.
     */
    private function openAmong(array $views): array
    {
        $byType = [];
        foreach ($views as $view) {
            $byType[$view->lineType()->value][] = $view->holding->public_id;
        }
        $open = [];
        foreach ($byType as $type => $holdingIds) {
            foreach (array_keys($this->ledger->openLinesAmong(InvoiceLineType::from($type), $holdingIds)) as $holdingId) {
                $open[(string) $holdingId] = true;
            }
        }

        return $open;
    }

    /**
     * Some payers on file, each once, read in one statement.
     *
     * @param  list<string>  $payerPersonIds  The payers' public ids.
     * @return array<int, string> Their public ids, by their row keys; one not on file is left out.
     */
    private function payersAmong(array $payerPersonIds): array
    {
        if ($payerPersonIds === []) {
            return [];
        }

        return array_map(strval(...), Person::query()->whereIn('public_id', $payerPersonIds)->pluck('public_id', 'id')->all());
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
