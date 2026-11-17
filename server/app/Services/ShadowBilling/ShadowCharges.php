<?php

declare(strict_types=1);

namespace App\Services\ShadowBilling;

use App\Contracts\People\PersonReferenceHolder;
use App\Enums\WorkingTable;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\People\PersonMerge;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\ShadowBilling\ShadowChargeRow;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * The shadow charges (docs/design.md MIG-15; the working table `shadow_charges`, D226): for each term of a
 * membership the import source bills, what this system would have charged, priced on the day the term fell
 * due. A term's charge is written once and never changed, so a second run writes nothing. A merge of two
 * people moves the merged person's charges to the person kept.
 */
final readonly class ShadowCharges implements PersonReferenceHolder
{
    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  WorkingStore  $store  Writes and reads the table.
     * @param  ClockInterface  $clock  When a charge is written.
     * @param  PublicIdGenerator  $ids  Each charge's own id.
     */
    public function __construct(
        private WorkingStore $store,
        private ClockInterface $clock,
        private PublicIdGenerator $ids,
    ) {}

    /**
     * Write what a term would have charged, unless its charge is written already.
     *
     * @param  Membership  $membership  The membership.
     * @param  Person  $payer  Who would have paid it.
     * @param  Plan  $plan  The plan it would have been billed at.
     * @param  string  $onDay  The day the term fell due, its first day, `Y-m-d`.
     * @param  PricedLine  $line  The term as priced on that day.
     * @return bool Whether it was written now.
     */
    public function write(Membership $membership, Person $payer, Plan $plan, string $onDay, PricedLine $line): bool
    {
        return $this->store->statement(
            WorkingTable::ShadowCharges,
            'INSERT INTO shadow_charges (public_id, on_day, membership_id, payer_person_id, plan_id, currency, before_tax, tax, total, written_at) '
            .'VALUES (?, ?::date, ?, ?, ?, ?, ?, ?, ?, ?::timestamptz) ON CONFLICT (membership_id, on_day) DO NOTHING',
            [
                $this->ids->next()->value, $onDay, $membership->id, $payer->id, $plan->id, $line->total()->currency,
                $line->beforeTax()->amount, $line->tax()->amount, $line->total()->amount,
                CarbonImmutable::instance($this->clock->now())->utc()->format(self::MOMENT_FORMAT),
            ],
        ) === 1;
    }

    /**
     * Every shadow charge, the oldest day first. Shadow billing runs only while the source bills, so the
     * table holds a few cycles of the memberships it bills.
     *
     * @return list<ShadowChargeRow>
     */
    public function all(): array
    {
        $rows = [];
        $query = $this->store->table(WorkingTable::ShadowCharges)
            ->join('memberships', 'memberships.id', '=', 'shadow_charges.membership_id')
            ->orderBy('shadow_charges.on_day')->orderBy('shadow_charges.id')
            ->select(['shadow_charges.id', 'shadow_charges.public_id', 'shadow_charges.on_day', 'shadow_charges.membership_id', 'memberships.public_id as membership_public_id',
                'shadow_charges.payer_person_id', 'shadow_charges.currency', 'shadow_charges.before_tax', 'shadow_charges.tax', 'shadow_charges.total']);
        foreach ($query->get() as $row) {
            $row = (array) $row;
            $currency = (string) $row['currency'];
            $rows[] = new ShadowChargeRow(
                (int) $row['id'],
                (string) $row['public_id'],
                (string) $row['on_day'],
                (int) $row['membership_id'],
                (string) $row['membership_public_id'],
                (int) $row['payer_person_id'],
                new Money((int) $row['before_tax'], $currency),
                new Money((int) $row['tax'], $currency),
                new Money((int) $row['total'], $currency),
            );
        }

        return $rows;
    }

    /**
     * The first day any charge fell due on: the day shadow billing began; null before it has.
     */
    public function firstDay(): ?string
    {
        $first = $this->store->table(WorkingTable::ShadowCharges)->min('on_day');

        return is_string($first) ? $first : null;
    }

    /**
     * A charge names its payer and nothing a merge could refuse.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the merged person's charges to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->store->statement(WorkingTable::ShadowCharges, 'UPDATE shadow_charges SET payer_person_id = ? WHERE payer_person_id = ?', [$merge->to->id, $merge->from->id]);
    }
}
