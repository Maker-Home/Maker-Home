<?php

declare(strict_types=1);

namespace App\Support\Api;

use Illuminate\Http\Response;

/**
 * The first answer to an idempotency key, as it was kept (docs/design.md API-4), with the people whose
 * records it held and what it showed of each (R129), and the people it named by a rule of their part.
 */
final readonly class StoredResponse
{
    /**
     * @param  string  $requestFingerprint  The fingerprint of the request it answered.
     * @param  int  $status  Its status.
     * @param  ?string  $contentType  Its content type, when it had a body.
     * @param  string  $body  Its body.
     * @param  array<string, list<string>>  $people  Each person whose record it held, by their public id, with
     *                                               the values of the visibility classes of their fields it showed.
     * @param  list<AuthorizedPerson>  $reached  Each person it named whom a rule of their part gave the caller.
     */
    public function __construct(
        public string $requestFingerprint,
        public int $status,
        public ?string $contentType,
        public string $body,
        public array $people = [],
        public array $reached = [],
    ) {}

    /**
     * The answer again, with its `ETag` read from its kept body ({@see EntityTagHeader}).
     */
    public function response(): Response
    {
        $response = new Response($this->body, $this->status, $this->contentType === null ? [] : ['Content-Type' => $this->contentType]);
        EntityTagHeader::set($response);

        return $response;
    }
}
