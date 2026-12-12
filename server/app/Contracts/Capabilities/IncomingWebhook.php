<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * One incoming webhook a plugin's outside system sent (docs/design.md INT-9): its body as it arrived, its
 * type and its headers: all of them at the door, and once it is stored only those the plugin's manifest
 * names. A stored webhook also carries the id of its row, the idempotency key of whatever the plugin does
 * for it, so a replay or a retried job repeats no outside effect. The body is never logged and never shown
 * in a dump (LOG-3).
 */
final readonly class IncomingWebhook
{
    /**
     * @param  string  $body  The body as it arrived, byte for byte.
     * @param  ?string  $contentType  Its `Content-Type`, as sent.
     * @param  array<string, string>  $headers  Its headers, by lower-case name, each the first value sent;
     *                                          once the webhook is stored, only those its manifest names.
     * @param  \DateTimeImmutable  $receivedAt  When it arrived.
     * @param  ?string  $idempotencyKey  The stored webhook's own id; null at the door, before it is stored.
     */
    public function __construct(
        #[\SensitiveParameter] public string $body,
        public ?string $contentType,
        public array $headers,
        public \DateTimeImmutable $receivedAt,
        public ?string $idempotencyKey = null,
    ) {}

    /**
     * A header's value, by any case of its name; null when it was not sent.
     *
     * @param  string  $name  The header's name.
     */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /**
     * What a dump shows: the size and the type, never the body or the headers' values.
     *
     * @return array{bytes: int, contentType: ?string, headers: list<string>}
     */
    public function __debugInfo(): array
    {
        return ['bytes' => strlen($this->body), 'contentType' => $this->contentType, 'headers' => array_keys($this->headers)];
    }
}
