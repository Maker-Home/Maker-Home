<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionRequests;

use App\Enums\SessionRequests\SessionRequestMessageWrittenAs;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A message about a program suggestion, as the API gives it (EVT-17, EVT-46): who wrote it and what
 * they were to the suggestion then, its words, and when. Its writer is a reference to a person, given as every
 * reference is (SEC-10). Neither side is given the other's address or channels.
 */
#[Example(['id' => 'Bs5kD8tL', 'sessionRequestId' => 'Hn6bT2sW', 'writtenAs' => 'steward', 'text' => 'We could run it on a Saturday afternoon. Would that suit you?', 'createdAt' => '2030-01-15T14:05:00Z'])]
final readonly class SessionRequestMessage
{
    /**
     * @param  PublicId  $id  The message's id.
     * @param  PublicId  $sessionRequestId  The suggestion it is about.
     * @param  ?Reference  $writtenBy  Who wrote it; null where an integration key wrote it, and to a caller not given the writer.
     * @param  ?Reference  $writtenByIntegrationKey  The integration key that wrote it, where a key did; null where a person did.
     * @param  SessionRequestMessageWrittenAs  $writtenAs  What the writer was to the suggestion when they wrote.
     * @param  string  $text  What they wrote, as plain text.
     * @param  \DateTimeInterface  $createdAt  When it was written.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $sessionRequestId,
        #[References('person')] public ?Reference $writtenBy,
        #[References('integrationKey')] public ?Reference $writtenByIntegrationKey,
        public SessionRequestMessageWrittenAs $writtenAs,
        public string $text,
        public \DateTimeInterface $createdAt,
    ) {}
}
