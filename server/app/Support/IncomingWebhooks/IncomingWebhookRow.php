<?php

declare(strict_types=1);

namespace App\Support\IncomingWebhooks;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Enums\IncomingWebhooks\IncomingWebhookState;
use App\Support\PublicId;

/**
 * One stored incoming call (docs/design.md OPS-13, INT-9), as the webhook queue holds it. Its body is
 * what its receiver kept of the call ({@see WebhookReceiver::redact()}),
 * never logged and never shown in a dump (LOG-3). A refused call keeps none, a call the purge cleared
 * keeps none and says when it was cleared, one whose kept body no key reads carries none and says so, and
 * a row read for a list carries none.
 */
final readonly class IncomingWebhookRow
{
    /**
     * @param  int  $id  Its row key: the order it arrived in. Never leaves the server.
     * @param  PublicId  $publicId  Its id.
     * @param  int  $pluginRecordId  The plugin's record.
     * @param  ?string  $recordKey  The record it is about, by the digest of the plugin's own key; null for a call refused at the door.
     * @param  IncomingWebhookState  $state  Where it stands.
     * @param  bool  $proven  Whether it has been proven.
     * @param  ?string  $contentType  Its type, as sent.
     * @param  ?string  $body  What its receiver kept of its body; null when nothing is kept or it was not read.
     * @param  int  $bodyBytes  How large its body was as it arrived, whether or not anything of it is kept.
     * @param  array<string, string>  $headers  The headers its plugin keeps after the door, by lower-case name.
     * @param  int  $attempts  How many times it has been tried.
     * @param  ?string  $lastError  What its last try failed with, or why it was refused.
     * @param  \DateTimeImmutable  $receivedAt  When it arrived.
     * @param  ?\DateTimeImmutable  $processedAt  When it was processed.
     * @param  ?\DateTimeImmutable  $bodyClearedAt  When what was kept of its body was cleared, after which
     *                                              it cannot be replayed; null for one never cleared.
     * @param  int  $askTries  How many tries asking its sender back could not reach the sender since it
     *                         was stored or last replayed.
     * @param  ?\DateTimeImmutable  $askedAt  When its sender was last asked about it; null when never.
     * @param  ?string  $startedBy  The run of the job that last began it; null when none has.
     * @param  bool  $keptUnreadable  Whether what is kept of its body was there and no key this process
     *                                holds reads it: its body is then null, and it can be neither
     *                                worked nor replayed, only given up.
     */
    public function __construct(
        public int $id,
        public PublicId $publicId,
        public int $pluginRecordId,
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
        public ?\DateTimeImmutable $bodyClearedAt = null,
        public int $askTries = 0,
        public ?\DateTimeImmutable $askedAt = null,
        public ?string $startedBy = null,
        public bool $keptUnreadable = false,
    ) {}

    /**
     * The call as it was stored, for its plugin: what was kept of its body, its type, the headers its plugin keeps,
     * and the row's id as the key that makes a repeat of the plugin's work safe.
     *
     * @throws \LogicException When its body was not kept or not read, which a caller checks first.
     */
    public function call(): IncomingWebhook
    {
        if ($this->body === null) {
            throw new \LogicException('A stored call is handed to its plugin only with its body.');
        }

        return new IncomingWebhook($this->body, $this->contentType, $this->headers, $this->receivedAt, $this->publicId->value);
    }

    /**
     * What a dump shows: everything but the body.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['publicId' => $this->publicId->value, 'state' => $this->state->value, 'proven' => $this->proven, 'attempts' => $this->attempts, 'bytes' => $this->bodyBytes, 'bodyKept' => $this->body !== null, 'keptUnreadable' => $this->keptUnreadable];
    }
}
