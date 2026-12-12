<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Enums\Payments\PaymentsChargeState;
use App\Models\Payments\Charge;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The charges, as their list reads them (docs/design.md PAY-16): the newest first, kept to some states
 * and to those stuck or not, which is {@see StuckAge}'s to say. Nothing is stored.
 */
final readonly class ChargeList
{
    /**
     * @param  CursorPager  $pager  Pages the charges.
     * @param  StuckAge  $stuck  Which charges are stuck.
     */
    public function __construct(private CursorPager $pager, private StuckAge $stuck) {}

    /**
     * One page of the charges, the newest first.
     *
     * @param  list<PaymentsChargeState>  $states  Only charges that stand in one of these; none for every state.
     * @param  ?bool  $stuck  Only those stuck, or only those not; null for both.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Charge>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(array $states, ?bool $stuck, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($states, $stuck);

        /** @var Page<Charge>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * Where a charge stands in the list of charges (docs/design.md ADM-1, PAY-16): the charges on either
     * side, its place and the total, placed by its own row whether or not the filters keep it now.
     *
     * @param  list<PaymentsChargeState>  $states  Only charges that stand in one of these; none for every state.
     * @param  ?bool  $stuck  Only those stuck, or only those not; null for both.
     * @param  Charge  $charge  The charge.
     * @return Neighbors<Charge>
     */
    public function neighbors(array $states, ?bool $stuck, Charge $charge): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($states, $stuck);

        /** @var Neighbors<Charge> */
        return $this->pager->neighbors($query, $charge);
    }

    /**
     * The list of charges, as a page of it and a charge's neighbors both read it: those the filters keep,
     * the newest first by row key, which holds no null and makes the order total.
     *
     * @param  list<PaymentsChargeState>  $states  Only charges that stand in one of these; none for every state.
     * @param  ?bool  $stuck  Only those stuck, or only those not; null for both.
     * @return Builder<Charge>
     */
    private function listQuery(array $states, ?bool $stuck): Builder
    {
        $query = Charge::query();
        if ($states !== []) {
            $query->whereIn('state', array_map(static fn (PaymentsChargeState $state): string => $state->value, $states));
        }
        if ($stuck !== null) {
            $query = $this->stuck->charges($query, $stuck);
        }

        return $query->orderByDesc('id');
    }
}
