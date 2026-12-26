<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The session of a signature request (AGR-6, AGR-8): its id and title, when the session
 * starts, and what the session still asks the person to sign now, so the place it was signed
 * at can say whether they are checked in or what is left.
 */
#[Example(['id' => 'Bs5kD8tL', 'title' => 'CNC router basics', 'startsAt' => '2030-05-11T18:00:00Z'])]
final readonly class SignatureRequestSession
{
    /**
     * @param  PublicId  $id  The session's id.
     * @param  string  $title  Its title.
     * @param  \DateTimeInterface  $startsAt  When the session starts.
     * @param  list<CheckInToSign>  $toSign  Each document the session asks to be signed that the person is not current in now, with who still signs it, in order, as their check-in gives it; empty once nothing is left, when the person is checked in.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
        public \DateTimeInterface $startsAt,
        #[Derived] public array $toSign,
    ) {}
}
