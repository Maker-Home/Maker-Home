<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\PathRecordResolver;
use App\Models\Notifications\Message;

/**
 * Resolves `messageId` in a path (docs/design.md SEC-10, MSG-8): a message to a person, by its public id. A
 * post to a shared place belongs to nobody, so its id is none. Whether the caller may reach the message, as its
 * person or with the permission to read every person's messages, is the permission function's, asked next.
 */
final readonly class MessagePathResolver implements PathRecordResolver
{
    /**
     * @param  MessageRecords  $records  The messages.
     */
    public function __construct(private MessageRecords $records) {}

    /**
     * The message to a person an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it, which do not narrow one.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Message
    {
        $message = $this->records->find($value);

        return $message?->person_id === null ? null : $message;
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
