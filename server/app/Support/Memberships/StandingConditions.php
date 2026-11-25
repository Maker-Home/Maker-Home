<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Contracts\Memberships\StandingCondition;

/**
 * The conditions that can hold a person at pending (docs/design.md MEM-6, the plan's decision 44), as each
 * part registers its own in its service provider. Standing asks them all once for every answer, a page of
 * a list included, and a cover any of them holds is held. One per process, bound as a singleton; with
 * none registered, nobody is held.
 */
final class StandingConditions
{
    /** @var list<\Closure(): StandingCondition> Each condition, made when first asked. */
    private array $makers = [];

    /** @var ?list<StandingCondition> The conditions, once made. */
    private ?array $made = null;

    /**
     * Register a condition.
     *
     * @param  \Closure(): StandingCondition  $maker  Makes the condition when standing first asks.
     */
    public function add(\Closure $maker): void
    {
        $this->makers[] = $maker;
        $this->made = null;
    }

    /**
     * The keys of the covers that some condition holds at pending at a moment ({@see CoverStart::key()}).
     *
     * @param  list<CoverStart>  $covers  The covers asked about.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<string, true>
     */
    public function held(array $covers, \DateTimeImmutable $at): array
    {
        return $this->heldAt([['covers' => $covers, 'at' => $at]])[0];
    }

    /**
     * The keys of the covers that some condition holds at pending at each of some moments, each condition
     * asked once for every moment.
     *
     * @param  list<array{covers: list<CoverStart>, at: \DateTimeImmutable}>  $asked  The covers asked about at each moment.
     * @return list<array<string, true>> In the order asked.
     */
    public function heldAt(array $asked): array
    {
        $held = array_fill(0, count($asked), []);
        $positions = [];
        $given = [];
        foreach ($asked as $position => $one) {
            if ($one['covers'] !== []) {
                $positions[] = $position;
                $given[] = $one;
            }
        }
        if ($given === [] || $this->makers === []) {
            return $held;
        }
        $this->made ??= array_map(static fn (\Closure $maker): StandingCondition => $maker(), $this->makers);
        foreach ($this->made as $condition) {
            foreach ($condition->heldPendingAt($given) as $index => $covers) {
                foreach ($covers as $cover) {
                    $held[$positions[$index]][$cover->key()] = true;
                }
            }
        }

        return $held;
    }
}
