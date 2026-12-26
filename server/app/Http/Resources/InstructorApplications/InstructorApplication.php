<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorApplications;

use App\Enums\InstructorApplications\InstructorApplicationState;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * An instructor application, as the API gives it (EVT-41): the person who asks to be
 * evaluated to teach a program, the program, what they know of it, where it stands, and when it was made
 * and ended. Its status is worked out from how it ended.
 */
#[Example(['id' => 'Bs5kD8tL', 'note' => 'I run a CNC router at work and have taught two coworkers.', 'state' => 'open', 'createdAt' => '2030-01-15T14:05:00Z', 'endedAt' => null])]
final readonly class InstructorApplication
{
    /**
     * @param  PublicId  $id  The application's id.
     * @param  ?Reference  $person  The person who applied; left out to a caller not signed in.
     * @param  Reference  $program  The program.
     * @param  string  $note  What they know of the program, in their own words.
     * @param  InstructorApplicationState  $state  Open, or how it ended.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?\DateTimeInterface  $endedAt  When it ended; null while it is open.
     */
    public function __construct(
        public PublicId $id,
        #[MayBeLeftOut] #[References('person')] public ?Reference $person,
        #[References('program')] public Reference $program,
        public string $note,
        public InstructorApplicationState $state,
        public \DateTimeInterface $createdAt,
        public ?\DateTimeInterface $endedAt,
    ) {}
}
