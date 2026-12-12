<?php

declare(strict_types=1);

namespace App\Enums\Notifications;

/**
 * How a person's account at a chat transport was tied to them (docs/design.md SLK-2, D149, D193).
 */
enum LinkedBy: string
{
    /** The system found it by matching the person's email address. */
    case Match = 'match';

    /** An admin tied it by hand. */
    case Hand = 'hand';

    /** An import tied it, from the account id the other system keeps for the person (MIG-2, D193). */
    case Import = 'import';

    /**
     * Whether a tie made this way replaces the person's tie made the other way at the same transport: one
     * by hand replaces any, an import's any but one by hand, and a match only a match (SLK-2, R243).
     *
     * @param  self  $existing  How the person's tie there was made.
     */
    public function mayReplace(self $existing): bool
    {
        return match ($this) {
            self::Hand => true,
            self::Import => $existing !== self::Hand,
            self::Match => $existing === self::Match,
        };
    }

    /**
     * Which of two ties at one transport a merge keeps on the person kept: one made by hand, then one an
     * import made, then a match (MEM-14).
     *
     * @param  self  $other  How the other was made.
     */
    public function outranks(self $other): bool
    {
        return $this->rank() > $other->rank();
    }

    /**
     * Its place in the order a merge keeps ties by.
     */
    private function rank(): int
    {
        return match ($this) {
            self::Hand => 3,
            self::Import => 2,
            self::Match => 1,
        };
    }
}
