<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorApplications;

use App\Enums\InstructorApplications\InstructorApplicationStatus;
use App\Http\Resources\Reference;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * An instructor application, as the API gives it (docs/design.md EVT-41): the person who asks to be
 * evaluated to teach a program, the program, what they know of it, where it stands, and when it was made
 * and ended. Its status is worked out from how it ended.
 */
final readonly class InstructorApplication
{
    /**
     * @param  PublicId  $id  The application's id.
     * @param  ?Reference  $person  The person who applied; left out to a caller not signed in.
     * @param  Reference  $program  The program.
     * @param  string  $note  What they know of the program, in their own words.
     * @param  InstructorApplicationStatus  $status  Open, or how it ended.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?\DateTimeInterface  $endedAt  When it ended; null while it is open.
     */
    public function __construct(
        public PublicId $id,
        #[MayBeLeftOut] #[References('person')] public ?Reference $person,
        #[References('program')] public Reference $program,
        public string $note,
        public InstructorApplicationStatus $status,
        public \DateTimeInterface $createdAt,
        public ?\DateTimeInterface $endedAt,
    ) {}
}
