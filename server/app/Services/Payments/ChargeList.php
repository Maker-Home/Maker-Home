<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Enums\Payments\PaymentsChargeState;
use App\Models\Payments\Charge;
use App\Support\Api\CursorPager;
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
     * @return Page<Charge>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(array $states, ?bool $stuck, PageRequest $page): Page|Refusal
    {
        $query = Charge::query();
        if ($states !== []) {
            $query->whereIn('state', array_map(static fn (PaymentsChargeState $state): string => $state->value, $states));
        }
        if ($stuck !== null) {
            $query = $this->stuck->charges($query, $stuck);
        }
        /** @var Builder<Model> $ordered The pager takes any model's query. */
        $ordered = $query->orderByDesc('id');

        /** @var Page<Charge>|Refusal */
        return $this->pager->page($ordered, $page);
    }
}
