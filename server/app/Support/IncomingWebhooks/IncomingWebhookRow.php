<?php

declare(strict_types=1);

namespace App\Support\IncomingWebhooks;

use App\Contracts\Capabilities\IncomingCall;
use App\Enums\IncomingWebhooks\IncomingWebhookState;
use App\Support\PublicId;

/**
 * One stored incoming call (docs/design.md OPS-13, INT-9), as the webhook queue holds it. Its body is
 * never logged and never shown in a dump (LOG-3). A refused call may have no body kept, and a row read
 * for a list carries none.
 */
final readonly class IncomingWebhookRow
{
    /**
     * @param  int  $id  Its row key: the order it arrived in. Never leaves the server.
     * @param  PublicId  $publicId  Its id.
     * @param  int  $providerRecordId  The provider's record.
     * @param  ?string  $recordKey  The record it is about, by the provider's own key; null for a call refused at the door.
     * @param  IncomingWebhookState  $state  Where it stands.
     * @param  bool  $proven  Whether it has been proven.
     * @param  ?string  $contentType  Its type, as sent.
     * @param  ?string  $body  Its body, byte for byte; null when it was not kept or was not read.
     * @param  int  $bodyBytes  How large its body was, whether or not it is kept.
     * @param  array<string, string>  $headers  The headers its provider keeps after the door, by lower-case name.
     * @param  int  $attempts  How many times it has been tried.
     * @param  ?string  $lastError  What its last try failed with, or why it was refused.
     * @param  \DateTimeImmutable  $receivedAt  When it arrived.
     * @param  ?\DateTimeImmutable  $processedAt  When it was processed.
     */
    public function __construct(
        public int $id,
        public PublicId $publicId,
        public int $providerRecordId,
        public ?string $recordKey,
        public IncomingWebhookState $state,
        public bool $proven,
        public ?string $contentType,
        #[\SensitiveParameter] public ?string $body,
        public int $bodyBytes,
        #[\SensitiveParameter] public array $headers,
        public int $attempts,
        public ?string $lastError,
        public \DateTimeImmutable $receivedAt,
        public ?\DateTimeImmutable $processedAt,
    ) {}

    /**
     * The call as it was stored, for its provider: its body, its type, the headers its provider keeps,
     * and the row's id as the key that makes a repeat of the provider's work safe.
     *
     * @throws \LogicException When its body was not kept or not read, which a caller checks first.
     */
    public function call(): IncomingCall
    {
        if ($this->body === null) {
            throw new \LogicException('A stored call is handed to its provider only with its body.');
        }

        return new IncomingCall($this->body, $this->contentType, $this->headers, $this->receivedAt, $this->publicId->value);
    }

    /**
     * What a dump shows: everything but the body.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['publicId' => $this->publicId->value, 'state' => $this->state->value, 'proven' => $this->proven, 'attempts' => $this->attempts, 'bytes' => $this->bodyBytes, 'bodyKept' => $this->body !== null];
    }
}
