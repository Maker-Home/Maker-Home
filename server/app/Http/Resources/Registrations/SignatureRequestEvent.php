<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Support\PublicId;

/**
 * The class of a signature request (docs/design.md AGR-6): its id and title, and when the meeting the
 * person waits at starts.
 */
final readonly class SignatureRequestEvent
{
    /**
     * @param  PublicId  $id  The event's id.
     * @param  string  $title  Its title.
     * @param  \DateTimeInterface  $startsAt  When the meeting the person waits at starts.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
        public \DateTimeInterface $startsAt,
    ) {}
}
