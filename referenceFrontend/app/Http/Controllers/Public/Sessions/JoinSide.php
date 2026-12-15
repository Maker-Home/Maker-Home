<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\ApiClient\Plan;
use App\ApiClient\PlanList;
use App\ApiClient\Refusal;
use App\Support\Admin\MembershipWords;

/**
 * The side of a session for members that offers joining (docs/design.md POR-18, D299), for
 * public/sessions/joinSide.blade.php: headed "Not a member yet?", one sentence that is true of any
 * organization, then, for a person who is not signed in, the organization's own reasons to join, a setting
 * an admin writes (readOrganization's `reasonsToJoin`), drawn as plain text with each line break kept;
 * then each plan joined online by its name and its price as `listPlans` gives them, and "See membership",
 * which leads to the join page. While no reasons are written, the side shows the plans alone. Where the
 * plans cannot be read, the side shows none and still leads to the join page, which says why in the
 * server's words.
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
     * @param  list<string>  $reasons  The lines of the organization's reasons to join, as it wrote them; empty while none are written.
     */
    public function __construct(
        public array $plans,
        public array $reasons = [],
    ) {}

    /**
     * The side, from what `listPlans` answered: the plans the public can buy that need no approval, in
     * the server's order.
     *
     * @param  PlanList|Refusal  $plans  The answer.
     * @param  ?string  $reasons  The organization's reasons to join as readOrganization answers them; null where none are written, or the side is not for a person who is not signed in.
     */
    public static function of(PlanList|Refusal $plans, ?string $reasons = null): self
    {
        $lines = $reasons === null || trim($reasons) === '' ? [] : explode("\n", str_replace(["\r\n", "\r"], "\n", $reasons));
        if ($plans instanceof Refusal) {
            return new self([], $lines);
        }
        $joined = array_filter($plans->items, static fn (Plan $plan): bool => $plan->publicCanBuy && ! $plan->needsApproval);

        return new self(array_values(array_map(static fn (Plan $plan): array => [
            'name' => $plan->name,
            'price' => MembershipWords::price($plan->price, $plan->term),
        ], $joined)), $lines);
    }
}
