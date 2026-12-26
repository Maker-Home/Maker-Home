<?php

declare(strict_types=1);

namespace App\Http\Resources\TeachingOffers;

use App\Enums\TeachingOffers\TeachingOfferState;
use App\Http\Resources\Reference;
use App\Http\Resources\SessionRequests\SessionSummary;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * An offer to teach, as the API gives it (EVT-18): the instructor who offers, the program,
 * the session it is for or the session made when it was accepted, the starts offered for a program, the note,
 * where it stands, and when it was made and ended. Its status is worked out from how it ended. It names
 * nobody who asked for the program.
 */
#[Example(['id' => 'Bs5kD8tL', 'starts' => ['2030-05-18T18:00:00Z', '2030-05-25T18:00:00Z'], 'note' => 'I can bring my own bits.', 'state' => 'open', 'createdAt' => '2030-01-15T14:05:00Z', 'endedAt' => null])]
final readonly class TeachingOffer
{
    /**
     * @param  PublicId  $id  The offer's id.
     * @param  ?Reference  $person  The instructor who offers; left out to a caller not signed in.
     * @param  Reference  $program  The program.
     * @param  ?SessionSummary  $session  For an offer for a session, that session; for an offer for a program, the session made when it was accepted; null until then.
     * @param  list<\DateTimeInterface>  $starts  For an offer for a program, the starts the instructor can teach, one to five; empty for an offer for a session.
     * @param  ?string  $note  The instructor's note; null for none.
     * @param  TeachingOfferState  $state  Open, or how it ended.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?\DateTimeInterface  $endedAt  When it ended; null while it is open.
     */
    public function __construct(
        public PublicId $id,
        #[MayBeLeftOut] #[References('person')] public ?Reference $person,
        #[References('program')] public Reference $program,
        public ?SessionSummary $session,
        public array $starts,
        public ?string $note,
        public TeachingOfferState $state,
        public \DateTimeInterface $createdAt,
        public ?\DateTimeInterface $endedAt,
    ) {}
}
