<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * A call the server makes to an outside address, as the contract's root block `webhooks` describes it
 * (docs/design.md API-1, INT-8): declared by the part that sends it, in its service provider, through
 * {@see OutgoingWebhooks}. Its body is a resource class, written as the schema of an answer is, so the
 * body the part sends and the body the contract describes are one declaration.
 */
final readonly class OutgoingWebhook
{
    /**
     * @param  string  $name  The entry's name under `webhooks`, lowerCamelCase.
     * @param  string  $operationId  Its operation id, lowerCamelCase.
     * @param  string  $tag  The tag it is listed under, one of the contract frame's.
     * @param  string  $summary  One line.
     * @param  string  $description  What a receiver needs to know.
     * @param  array<string, array{description: string, schema: array<string, mixed>}>  $headers  The headers every
     *                                                                                            call carries, by name, each required.
     * @param  class-string  $body  The resource class of the JSON body.
     * @param  string  $answered  What an answer in the 200s means.
     */
    public function __construct(
        public string $name,
        public string $operationId,
        public string $tag,
        public string $summary,
        public string $description,
        public array $headers,
        public string $body,
        public string $answered,
    ) {}
}
