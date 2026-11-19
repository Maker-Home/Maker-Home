<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\Access\AccessAgreements;
use App\Enums\Access\WaiverStatus;
use App\Models\People\Person;

/**
 * The waiver for a unit test of the decider: every person stands in it as the test said, current unless
 * it says otherwise, and each moment asked about is kept.
 */
final class ScriptedAccessAgreements implements AccessAgreements
{
    /** Where every person stands in the waiver. */
    public WaiverStatus $status = WaiverStatus::Current;

    /** @var list<\DateTimeImmutable> Each moment asked about, in order. */
    public array $askedAt = [];

    /**
     * Where the person stands: what the test said.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment, kept.
     */
    #[\Override]
    public function waiverOf(Person $person, \DateTimeImmutable $at): WaiverStatus
    {
        $this->askedAt[] = $at;

        return $this->status;
    }
}
