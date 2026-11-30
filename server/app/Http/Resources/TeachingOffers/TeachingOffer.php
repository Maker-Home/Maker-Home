<?php

declare(strict_types=1);

namespace App\Http\Resources\TeachingOffers;

use App\Enums\TeachingOffers\TeachingOfferStatus;
use App\Http\Resources\ClassRequests\ClassSummary;
use App\Http\Resources\Reference;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * An offer to teach, as the API gives it (docs/design.md EVT-18): the instructor who offers, the course,
 * the class it is for or the class made when it was accepted, the starts offered for a course, the note,
 * where it stands, and when it was made and ended. Its status is worked out from how it ended. It names
 * nobody who asked for the course.
 */
final readonly class TeachingOffer
{
    /**
     * @param  PublicId  $id  The offer's id.
     * @param  ?Reference  $person  The instructor who offers; left out to a caller not signed in.
     * @param  Reference  $course  The course.
     * @param  ?ClassSummary  $event  For an offer for a class, that class; for an offer for a course, the class made when it was accepted; null until then.
     * @param  list<\DateTimeInterface>  $starts  For an offer for a course, the starts the instructor can teach, one to five; empty for an offer for a class.
     * @param  ?string  $note  The instructor's note; null for none.
     * @param  TeachingOfferStatus  $status  Open, or how it ended.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?\DateTimeInterface  $endedAt  When it ended; null while it is open.
     */
    public function __construct(
        public PublicId $id,
        #[MayBeLeftOut] #[References('person')] public ?Reference $person,
        #[References('course')] public Reference $course,
        public ?ClassSummary $event,
        public array $starts,
        public ?string $note,
        public TeachingOfferStatus $status,
        public \DateTimeInterface $createdAt,
        public ?\DateTimeInterface $endedAt,
    ) {}
}
