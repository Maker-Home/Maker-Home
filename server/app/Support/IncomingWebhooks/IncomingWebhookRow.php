<?php

declare(strict_types=1);

namespace App\Support\IncomingWebhooks;

use App\Contracts\Capabilities\IncomingCall;
use App\Enums\IncomingWebhooks\IncomingWebhookState;
use App\Support\PublicId;

/**
 * One stored incoming call (docs/design.md OPS-13, INT-9), as the webhook queue holds it. Its body is
 * never logged and never shown in a dump (LOG-3).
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
     * @param  string  $body  Its body, byte for byte.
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
        #[\SensitiveParameter] public string $body,
        public int $attempts,
        public ?string $lastError,
        public \DateTimeImmutable $receivedAt,
        public ?\DateTimeImmutable $processedAt,
    ) {}

    /**
     * The call as it was stored, for its provider: its body and its type, and no headers.
     */
    public function call(): IncomingCall
    {
        return new IncomingCall($this->body, $this->contentType, [], $this->receivedAt);
    }

    /**
     * What a dump shows: everything but the body.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['publicId' => $this->publicId->value, 'state' => $this->state->value, 'proven' => $this->proven, 'attempts' => $this->attempts, 'bytes' => strlen($this->body)];
    }
}
