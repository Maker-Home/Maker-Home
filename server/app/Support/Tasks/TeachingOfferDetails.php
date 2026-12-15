<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Support\PublicId;

/**
 * What a task of the list of offers to teach is for (docs/design.md EVT-18, QUE-2): the program's name,
 * the class with its day for an offer for a class, and how many starts an offer for a program gives. No
 * number of the demand and nobody who asked. Computed when the task is read.
 */
final readonly class TeachingOfferDetails
{
    /**
     * @param  string  $programName  The program's name.
     * @param  ?PublicId  $sessionId  For an offer for a class, the session's public id; null for one for a program.
     * @param  ?\DateTimeImmutable  $sessionStartsAt  For an offer for a class, when it starts; null for one for a program.
     * @param  ?int  $startCount  For an offer for a program, how many starts it gives; null for one for a class.
     */
    public function __construct(
        public string $programName,
        public ?PublicId $sessionId,
        public ?\DateTimeImmutable $sessionStartsAt,
        public ?int $startCount,
    ) {}
}
