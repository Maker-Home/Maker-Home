<?php

declare(strict_types=1);

namespace Tests\Support\Stubs;

use App\Contracts\Billing\BilledThing;
use App\Contracts\Billing\DueItemSource;
use App\Enums\Memberships\MembershipBiller;
use App\Support\Ledger\DueItem;

/**
 * A source of things to bill a test registers: it answers, for one biller, the items the test gave it for
 * each payer and day, and the billed things the test gave it for each payer.
 */
final class SampleDueItemSource implements DueItemSource
{
    /** @var array<string, array<string, list<DueItem>>> The items due, by day and then by payer. */
    private array $due = [];

    /** @var array<string, list<BilledThing>> The billed things, by payer. */
    private array $things = [];

    /**
     * @param  MembershipBiller  $biller  The one biller it answers for.
     */
    public function __construct(private readonly MembershipBiller $biller = MembershipBiller::Here) {}

    /**
     * Have something fall due for a payer on a day.
     *
     * @param  string  $payerPersonId  The payer.
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  DueItem  $item  What falls due.
     */
    public function fallsDue(string $payerPersonId, string $onDay, DueItem $item): void
    {
        $this->due[$onDay][$payerPersonId][] = $item;
    }

    /**
     * Have a thing billed to a payer.
     *
     * @param  string  $payerPersonId  The payer.
     * @param  BilledThing  $thing  The thing.
     */
    public function bills(string $payerPersonId, BilledThing $thing): void
    {
        $this->things[$payerPersonId][] = $thing;
    }

    /**
     * The payers given something due on the day.
     *
     * @param  string  $date  The day.
     * @param  MembershipBiller  $biller  Who bills it.
     * @return list<string>
     */
    #[\Override]
    public function listPayersDue(string $date, MembershipBiller $biller): array
    {
        return $biller === $this->biller ? array_map(strval(...), array_keys($this->due[$date] ?? [])) : [];
    }

    /**
     * What was given as due for each payer on each day asked.
     *
     * @param  array<string, list<string>>  $daysByPayer  The days asked of each payer.
     * @param  MembershipBiller  $biller  Who bills it.
     * @return array<string, array<string, list<DueItem>>>
     */
    #[\Override]
    public function listItemsDueByPayer(array $daysByPayer, MembershipBiller $biller): array
    {
        if ($biller !== $this->biller) {
            return [];
        }
        $items = [];
        foreach ($daysByPayer as $payerPersonId => $days) {
            foreach ($days as $onDay) {
                if (($this->due[$onDay][$payerPersonId] ?? []) !== []) {
                    $items[$payerPersonId][$onDay] = $this->due[$onDay][$payerPersonId];
                }
            }
        }

        return $items;
    }

    /**
     * What was given as billed to each payer.
     *
     * @param  list<string>  $payerPersonIds  The payers.
     * @param  string  $date  The day, unread.
     * @return array<string, list<BilledThing>>
     */
    #[\Override]
    public function listBilledThingsByPayer(array $payerPersonIds, string $date): array
    {
        return array_intersect_key($this->things, array_flip($payerPersonIds));
    }
}
