<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Contracts\Billing\BilledThing;
use App\Contracts\Billing\DueItemSource;
use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\Standing;
use App\Enums\Services\ServiceHoldingState;
use App\Models\People\Person;
use App\Models\Services\ServiceHolding;
use App\Models\Services\UnitRelease;
use App\Services\Ledger\LedgerReader;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Memberships\MembershipFacts;
use App\Support\Services\ServiceHoldingView;
use Illuminate\Database\Eloquent\Builder;

/**
 * The holdings of extra services as the billing schedule asks them (docs/design.md SVC-3, SVC-5, PAY-33,
 * MIG-14): the source of the type of line `serviceTerm`. A holding falls due on the day after its last
 * paid day, and stays due within its service's grace, so a day the schedule missed is picked up; it is
 * billed for one whole term counted from its account's billing day, at its term's price. Left out: a
 * holding whose take was undone, whose ending was asked for or whose unit was found empty; one billed by
 * another system than the biller asked about; one whose holder's membership has lapsed or ended on the day,
 * or who no membership covers (SVC-5); and one with a line not yet paid in full, so a renewal raised and
 * not yet paid is not raised again. It writes nothing.
 */
final readonly class ServiceHoldingDues implements DueItemSource
{
    /** The standings on which a holding stops renewing (SVC-5). */
    private const array STOPPED = [Standing::Lapsed, Standing::Ended];

    /**
     * @param  ServiceHoldingReader  $reader  The holdings read whole.
     * @param  MembershipStandings  $standings  Each holder's standing on the day.
     * @param  LedgerReader  $ledger  The lines of a holding not yet paid in full.
     */
    public function __construct(
        private ServiceHoldingReader $reader,
        private MembershipStandings $standings,
        private LedgerReader $ledger,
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
        foreach ($this->due($this->running()->where('billed_by', $biller->value), $onDay) as $view) {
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
        foreach ($this->due($this->running()->where('billed_by', $biller->value)->where('payer_person_id', $payer->id), $onDay) as $view) {
            $from = (string) $view->facts->nextDueOn();
            $term = new Term(new BillingDay($view->holding->counted_from), $view->term->term, $from);
            $items[] = new DueItem(InvoiceLineType::ServiceTerm, $view->holding->public_id, $view->words(), $view->term->price(), new LineTerm($from, $term->lastDay), $view->service->tax_class_key);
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
            if ($state === ServiceHoldingState::Ended) {
                continue;
            }
            $paidThrough = $view->facts->paidThrough;
            $things[] = new BilledThing(
                InvoiceLineType::ServiceTerm,
                $view->holding->public_id,
                $view->words(),
                $paidThrough === null ? null : new LineTerm(min($view->holding->started_on, $paidThrough), $paidThrough),
                self::stateWords($state, $view->holding->ending_asked_at !== null),
                $paidThrough,
                $view->facts->nextDueOn(),
            );
        }

        return $things;
    }

    /**
     * The holdings of a query that fall due on a day.
     *
     * @param  Builder<ServiceHolding>  $query  The holdings asked about.
     * @param  string  $onDay  The day, `Y-m-d`.
     * @return list<ServiceHoldingView>
     */
    private function due(Builder $query, string $onDay): array
    {
        $due = [];
        foreach ($this->views($query) as $view) {
            $next = $view->facts->nextDueOn();
            if ($next === null || $next > $onDay || MembershipFacts::addDays($next, $view->facts->graceDays) < $onDay) {
                continue;
            }
            $standing = $this->standings->personOn($view->holder, $onDay)->standing;
            if ($standing === null || in_array($standing, self::STOPPED, true)) {
                continue;
            }
            if ($this->ledger->openLinesFor(InvoiceLineType::ServiceTerm, $view->holding->public_id) !== []) {
                continue;
            }
            $due[] = $view;
        }

        return $due;
    }

    /**
     * The holdings of a query read whole, the oldest first.
     *
     * @param  Builder<ServiceHolding>  $query  The holdings.
     * @return list<ServiceHoldingView>
     */
    private function views(Builder $query): array
    {
        $views = [];
        foreach ($query->orderBy('id')->get()->chunk(200) as $chunk) {
            /** @var list<ServiceHolding> $holdings */
            $holdings = array_values($chunk->all());
            $views = [...$views, ...$this->reader->views($holdings)];
        }

        return $views;
    }

    /**
     * The holdings that may still renew: not undone, not asked to end, their unit not found empty.
     *
     * @return Builder<ServiceHolding>
     */
    private function running(): Builder
    {
        return $this->held()->whereNull('ending_asked_at');
    }

    /**
     * The holdings not undone whose unit was not found empty.
     *
     * @return Builder<ServiceHolding>
     */
    private function held(): Builder
    {
        return ServiceHolding::query()->whereNull('undone_at')->whereNotIn('id', UnitRelease::query()->select('service_holding_id'));
    }

    /**
     * How a holding stands, in words for its payer.
     *
     * @param  ServiceHoldingState  $state  Where it stands.
     * @param  bool  $ending  Whether ending it was asked for.
     */
    private static function stateWords(ServiceHoldingState $state, bool $ending): string
    {
        return match ($state) {
            ServiceHoldingState::Active => $ending ? 'ending' : 'active',
            ServiceHoldingState::Grace => 'in grace period',
            ServiceHoldingState::Expired => 'expired',
            ServiceHoldingState::Ended => 'ended',
        };
    }
}
