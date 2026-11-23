<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Support\Contract\Derived;
use App\Support\PublicId;

/**
 * The class of a signature request (docs/design.md AGR-6, AGR-8): its id and title, when the meeting the
 * person waits at starts, and what the class still asks the person to sign now, so the place it was signed
 * at can say whether they are checked in or what is left.
 */
final readonly class SignatureRequestEvent
{
    /**
     * @param  PublicId  $id  The event's id.
     * @param  string  $title  Its title.
     * @param  \DateTimeInterface  $startsAt  When the meeting the person waits at starts.
     * @param  list<CheckInToSign>  $toSign  Each document the class asks to be signed that the person is not current in now, with who still signs it, in order, as their check-in gives it; empty once nothing is left, when the person is checked in.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
        public \DateTimeInterface $startsAt,
        #[Derived] public array $toSign,
    ) {}
}
