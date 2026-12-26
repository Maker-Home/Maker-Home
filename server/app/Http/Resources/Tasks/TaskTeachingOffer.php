<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Support\Contract\Example;
use App\Support\PublicId;
use App\Support\Tasks\TeachingOfferDetails;

/**
 * What an offer to teach is for, as the API gives it on a task of the list of offers to teach
 * (EVT-18): the program's name, the session and its day for an offer for a session, and how many
 * starts an offer for a program gives. It tells no number of the demand and nobody who asked.
 */
#[Example(['programName' => 'CNC router basics', 'sessionId' => 'Fy7nG3wR', 'sessionStartsAt' => '2030-05-18T18:00:00Z', 'startCount' => null])]
final readonly class TaskTeachingOffer
{
    /**
     * @param  string  $programName  The program's name.
     * @param  ?PublicId  $sessionId  For an offer for a session, the session; null for an offer for a program.
     * @param  ?\DateTimeInterface  $sessionStartsAt  For an offer for a session, when it starts; null for an offer for a program.
     * @param  ?int  $startCount  For an offer for a program, how many starts the instructor offered, one to five; null for an offer for a session.
     */
    public function __construct(
        public string $programName,
        public ?PublicId $sessionId,
        public ?\DateTimeInterface $sessionStartsAt,
        public ?int $startCount,
    ) {}

    /**
     * The answer for what an offer is for.
     *
     * @param  TeachingOfferDetails  $facts  What the task list found.
     */
    public static function of(TeachingOfferDetails $facts): self
    {
        return new self($facts->programName, $facts->sessionId, $facts->sessionStartsAt, $facts->startCount);
    }
}
