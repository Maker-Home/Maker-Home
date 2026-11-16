<?php

declare(strict_types=1);

namespace App\Support\Pricing;

use App\Enums\Pricing\ClaimingOrderType;

/**
 * Who answers whether each type of order that claims discount codes is still live (docs/design.md
 * PAY-17; the plan's decision 11): the part that makes orders of a type registers its answer here once,
 * from its own service provider's `boot()`. An order is live while it waits or is done; one dropped,
 * failed or abandoned is not, and its claim no longer counts as a use. So a use stranded by an order that
 * never ended is freed by the order's own state, derived when it is asked, and never by a sweep.
 *
 * Until a type is registered every order of it counts as live: a code then gives no more uses than it
 * allows, and `mh seams waiting` names the type.
 */
final class ClaimingOrders
{
    /** @var array<string, \Closure(list<string>): list<string>> By the type's value. */
    private array $answers = [];

    /**
     * Register the answer for one type.
     *
     * @param  ClaimingOrderType  $type  The type.
     * @param  \Closure(list<string>): list<string>  $live  Given references of orders of the type, those of
     *                                                      them still live. It reads and never writes. An
     *                                                      order it answers not live is never live again:
     *                                                      its claim is refused for good, and its use may
     *                                                      go to another order at once.
     *
     * @throws \LogicException When the type has an answer already.
     */
    public function register(ClaimingOrderType $type, \Closure $live): void
    {
        if (isset($this->answers[$type->value])) {
            throw new \LogicException("The type of claiming order {$type->value} is registered already.");
        }
        $this->answers[$type->value] = $live;
    }

    /**
     * Whether a part answers for a type.
     *
     * @param  ClaimingOrderType  $type  The type.
     */
    public function isRegistered(ClaimingOrderType $type): bool
    {
        return isset($this->answers[$type->value]);
    }

    /**
     * Which of some orders of one type are live: every one of them where no part answers for the type.
     *
     * @param  ClaimingOrderType  $type  The type.
     * @param  list<string>  $references  The orders' references.
     * @return list<string> The references of those still live.
     */
    public function live(ClaimingOrderType $type, array $references): array
    {
        $answer = $this->answers[$type->value] ?? null;
        if ($answer === null || $references === []) {
            return $references;
        }

        return array_values(array_intersect($references, $answer($references)));
    }
}
