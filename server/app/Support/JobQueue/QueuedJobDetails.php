<?php

declare(strict_types=1);

namespace App\Support\JobQueue;

use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\RequestIds;

/**
 * The facts the queue keeps in a job's payload, under its own key: the item's id, its type, the request
 * that led to it, the person who caused it, the first-party frontend that request came through, its key
 * and the origin it stated once checked, so a link the job causes lands there (API-13), and, once it has failed for good, how many attempts it had and
 * what it failed with, as a person may read it. Laravel's own fields beside it are left as Laravel writes
 * them.
 *
 * The block is written with its id first and its type second, and the item's id is a public id of
 * fixed length, so the block's opening is fixed text ({@see opening()}): Laravel's tables are searched by that
 * text, since a payload may hold an escaped NUL that PostgreSQL refuses to read as JSON.
 */
final readonly class QueuedJobDetails
{
    /** The payload's key for the block. */
    public const string PAYLOAD_KEY = 'mhJob';

    /** The length of an item's id: a public id. */
    public const int ID_LENGTH = PublicId::LENGTH;

    /**
     * @param  string  $id  The item's public id.
     * @param  string  $type  What the work is: the job class's short name, lower camel case.
     * @param  ?string  $requestId  The request id it was pushed under (LOG-2).
     * @param  ?string  $forPersonId  The public id of the person who caused it, when a person did.
     * @param  ?int  $attempts  The attempts it had when it failed for good; null before.
     * @param  ?string  $lastError  What it failed with for good, as a person may read it; null before.
     * @param  ?string  $frontendKeyId  The public id of the frontend's key the request came through.
     * @param  ?string  $frontendOrigin  The origin that frontend stated, checked; null for none.
     */
    public function __construct(
        public string $id,
        public string $type,
        public ?string $requestId,
        public ?string $forPersonId,
        public ?int $attempts,
        public ?string $lastError = null,
        public ?string $frontendKeyId = null,
        public ?string $frontendOrigin = null,
    ) {}

    /**
     * The text a payload holds where its block opens, up to the item's id and the quote after it: the
     * id given, or, with none, the block of any item.
     *
     * @param  ?string  $id  The item's id, or null for any.
     */
    public static function opening(?string $id = null): string
    {
        return '"'.self::PAYLOAD_KEY.'":{"id":"'.($id === null ? '' : $id.'"');
    }

    /**
     * The type of a job, from the name Laravel gives it.
     *
     * @param  string  $displayName  Laravel's display name, a class name for a job object.
     */
    public static function typeOf(string $displayName): string
    {
        $short = substr($displayName, (int) strrpos('\\'.$displayName, '\\'));

        return mb_substr(lcfirst($short), 0, 100);
    }

    /**
     * The facts in a payload, when the payload carries them whole.
     *
     * @param  array<array-key, mixed>  $payload  A decoded payload.
     */
    public static function fromPayload(array $payload): ?self
    {
        $block = $payload[self::PAYLOAD_KEY] ?? null;
        if (! is_array($block) || ! is_string($block['id'] ?? null) || ! is_string($block['type'] ?? null)
            || PublicId::fromText($block['id']) instanceof Refusal) {
            return null;
        }
        $requestId = $block['requestId'] ?? null;
        $forPersonId = $block['forPersonId'] ?? null;
        $attempts = $block['attempts'] ?? null;
        $lastError = $block['lastError'] ?? null;
        $frontendKeyId = $block['frontendKeyId'] ?? null;
        $frontendOrigin = $block['frontendOrigin'] ?? null;
        $frontendKeyId = is_string($frontendKeyId) && ! PublicId::fromText($frontendKeyId) instanceof Refusal ? $frontendKeyId : null;

        return new self(
            $block['id'],
            $block['type'],
            is_string($requestId) && RequestIds::isWellFormed($requestId) ? $requestId : null,
            is_string($forPersonId) && ! PublicId::fromText($forPersonId) instanceof Refusal ? $forPersonId : null,
            is_int($attempts) ? $attempts : null,
            is_string($lastError) ? $lastError : null,
            $frontendKeyId,
            $frontendKeyId !== null && is_string($frontendOrigin) ? $frontendOrigin : null,
        );
    }

    /**
     * The facts as the payload keeps them.
     *
     * @return array{id: string, type: string, requestId: ?string, forPersonId: ?string, frontendKeyId?: string, frontendOrigin?: string, attempts?: int, lastError?: string}
     */
    public function toArray(): array
    {
        $block = ['id' => $this->id, 'type' => $this->type, 'requestId' => $this->requestId, 'forPersonId' => $this->forPersonId];
        if ($this->frontendKeyId !== null) {
            $block['frontendKeyId'] = $this->frontendKeyId;
        }
        if ($this->frontendOrigin !== null) {
            $block['frontendOrigin'] = $this->frontendOrigin;
        }
        if ($this->attempts !== null) {
            $block['attempts'] = $this->attempts;
        }
        if ($this->lastError !== null) {
            $block['lastError'] = $this->lastError;
        }

        return $block;
    }

    /**
     * The same facts, with the attempts a job had when it failed for good and what it failed with.
     *
     * @param  int  $attempts  The attempts.
     * @param  ?string  $lastError  The failure, as a person may read it.
     */
    public function withFailure(int $attempts, ?string $lastError): self
    {
        return new self($this->id, $this->type, $this->requestId, $this->forPersonId, $attempts, $lastError, $this->frontendKeyId, $this->frontendOrigin);
    }

    /**
     * The same facts as the job had before it failed: no attempts and no error, for a job tried again.
     */
    public function beforeFailure(): self
    {
        return new self($this->id, $this->type, $this->requestId, $this->forPersonId, null, null, $this->frontendKeyId, $this->frontendOrigin);
    }
}
