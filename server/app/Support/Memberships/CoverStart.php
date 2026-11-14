<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Contracts\Memberships\StandingCondition;

/**
 * A person and the day a membership began to cover them, as standing asks a
 * {@see StandingCondition} about them. The day is the first day of the membership's earliest span, or for a
 * membership that covers a household the first day of the person's place in it where that is later, in the
 * organization's days.
 */
final readonly class CoverStart
{
    /**
     * @param  int  $personKey  The person's row key.
     * @param  string  $beganOn  The day the cover began, `Y-m-d`.
     */
    public function __construct(
        public int $personKey,
        public string $beganOn,
    ) {}

    /**
     * What tells one cover from another: the person and the day.
     */
    public function key(): string
    {
        return $this->personKey.'@'.$this->beganOn;
    }
}
