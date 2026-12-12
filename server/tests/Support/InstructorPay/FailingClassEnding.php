<?php

declare(strict_types=1);

namespace Tests\Support\InstructorPay;

use App\Contracts\Events\ClassEnding;
use App\Models\Events\Event;

/**
 * A part of what ends with a class that fails, registered after the others, for the tests of a submission
 * that fails after the pay part has kept what is in force.
 */
final readonly class FailingClassEnding implements ClassEnding
{
    /**
     * Fail.
     *
     * @param  Event  $event  The class.
     * @param  \DateTimeImmutable  $at  The moment of the submission.
     *
     * @throws \RuntimeException Always.
     */
    #[\Override]
    public function recordEnding(Event $event, \DateTimeImmutable $at): void
    {
        throw new \RuntimeException('A part failed as the class ended.');
    }
}
