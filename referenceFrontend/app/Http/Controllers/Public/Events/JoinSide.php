<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\Plan;
use App\ApiClient\PlanList;
use App\ApiClient\Refusal;
use App\Support\Admin\MembershipWords;

/**
 * The side of an event for members that offers joining (docs/design.md POR-18, D299), for
 * public/events/joinSide.blade.php: headed "Not a member yet?", one sentence that is true of any
 * organization, each plan joined online by its name and its price as `listPlans` gives them, and "See
 * membership", which leads to the join page. Where the organization's own reasons to join are written is
 * not decided yet (question 99), so the side shows the plans alone. Where the plans cannot be read, the
 * side shows none and still leads to the join page, which says why in the server's words.
 */
final readonly class JoinSide
{
    /** The side's title. */
    public const string TITLE = 'Not a member yet?';

    /** The sentence under the title. */
    public const string LINE = 'Members-only classes and the member price are yours as soon as you have paid.';

    /** The button that leads to the join page. */
    public const string BUTTON = 'See membership';

    /**
     * @param  list<array{name: string, price: string}>  $plans  Each plan joined online, by its name, and its price with how often.
     */
    public function __construct(
        public array $plans,
    ) {}

    /**
     * The side, from what `listPlans` answered: the plans the public can buy that need no approval, in
     * the server's order.
     *
     * @param  PlanList|Refusal  $plans  The answer.
     */
    public static function of(PlanList|Refusal $plans): self
    {
        if ($plans instanceof Refusal) {
            return new self([]);
        }
        $joined = array_filter($plans->items, static fn (Plan $plan): bool => $plan->publicCanBuy && ! $plan->needsApproval);

        return new self(array_values(array_map(static fn (Plan $plan): array => [
            'name' => $plan->name,
            'price' => MembershipWords::price($plan->price, $plan->term),
        ], $joined)));
    }
}
