<?php

declare(strict_types=1);

namespace App\Support\Api;

use Illuminate\Http\Response;

/**
 * The first answer to an idempotency key, as it was kept (docs/design.md API-4), with the people whose
 * records it held and what it showed of each (R129).
 */
final readonly class StoredAnswer
{
    /**
     * @param  string  $requestFingerprint  The fingerprint of the request it answered.
     * @param  int  $status  Its status.
     * @param  ?string  $contentType  Its content type, when it had a body.
     * @param  string  $body  Its body.
     * @param  array<string, list<string>>  $people  Each person whose record it held, by their public id, with
     *                                               the values of the visibility classes of their fields it showed.
     */
    public function __construct(
        public string $requestFingerprint,
        public int $status,
        public ?string $contentType,
        public string $body,
        public array $people = [],
    ) {}

    /**
     * The answer again.
     */
    public function response(): Response
    {
        return new Response($this->body, $this->status, $this->contentType === null ? [] : ['Content-Type' => $this->contentType]);
    }
}
