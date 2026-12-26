<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * An earlier session of the same program that a person on a roster came to and was marked Did not complete in,
 * with the note left for whoever teaches them next (EVT-10).
 */
#[Example(['endsAt' => '2030-05-04T18:30:00Z', 'note' => 'Finished the cuts; still needs to change a bit on their own.'])]
final readonly class NotCompletedBefore
{
    /**
     * @param  Reference  $session  The earlier session.
     * @param  \DateTimeInterface  $endsAt  When it ended.
     * @param  string  $note  Why they did not complete it, and what was left to do, in the instructor's words.
     */
    public function __construct(
        #[References('session')] public Reference $session,
        public \DateTimeInterface $endsAt,
        public string $note,
    ) {}
}
