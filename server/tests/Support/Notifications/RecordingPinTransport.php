<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Contracts\Capabilities\ChatChannelDescription;
use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\Capabilities\MessageDestinationList;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * A {@see RecordingTransport} that also keeps pinned destinations (docs/design.md MSG-12): each destination the
 * test gives a text in the outbox is listed with the most characters the outbox names, and its text is read
 * and written there, every call recorded in order. While the test sets a refusal, every read and write
 * answers it. A text written passes through what the test gives, as an outside system that normalizes it,
 * and is answered as it is then kept, unless the test makes the answer of a write that landed lost. A
 * destination the test gave no text, or a text longer than the most, is refused as an outside system refuses a
 * destination it cannot write.
 */
final readonly class RecordingPinTransport extends RecordingTransport implements ChatChannelDescription
{
    /**
     * The destinations the test names, with each pinned destination listed with its most, after them.
     *
     * @throws \RuntimeException When the test makes it throw.
     */
    #[\Override]
    public function listDestinations(): MessageDestinationList|Refusal
    {
        $destinations = parent::listDestinations();
        if ($destinations instanceof Refusal || $this->outbox->destinationsAnswer !== null) {
            return $destinations;
        }
        $listed = [];
        foreach ($destinations->destinations as $destination) {
            $listed[$destination->id] = array_key_exists($destination->id, $this->outbox->descriptions) ? new MessageDestination($destination->id, $destination->name, $destination->private, $this->outbox->descriptionMaxLength) : $destination;
        }
        foreach (array_keys($this->outbox->descriptions) as $destination) {
            $listed[$destination] ??= new MessageDestination($destination, 'Name of '.$destination, false, $this->outbox->descriptionMaxLength);
        }

        return new MessageDestinationList(array_values($listed));
    }

    /**
     * The text a pinned destination holds.
     *
     * @param  string  $channelId  The chat channel's id.
     */
    #[\Override]
    public function getDescription(string $channelId): string|Refusal
    {
        $this->outbox->descriptionReads[] = $channelId;
        if ($this->outbox->persistentRefusal !== null) {
            return $this->outbox->persistentRefusal;
        }

        return $this->outbox->descriptions[$channelId] ?? self::noSuchDestination();
    }

    /**
     * Write a text in a pinned destination, and answer it as it is then kept.
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  string  $text  The text.
     */
    #[\Override]
    public function setDescription(string $channelId, string $text): string|Refusal
    {
        $this->outbox->descriptionWrites[] = ['destination' => $channelId, 'text' => $text];
        if ($this->outbox->persistentRefusal !== null) {
            return $this->outbox->persistentRefusal;
        }
        if (! array_key_exists($channelId, $this->outbox->descriptions) || mb_strlen($text) > $this->outbox->descriptionMaxLength) {
            return self::noSuchDestination();
        }
        $kept = $this->outbox->persistentNormalize === null ? $text : ($this->outbox->persistentNormalize)($text);
        $this->outbox->descriptions[$channelId] = $kept;

        return $this->outbox->persistentWriteLost ?? $kept;
    }

    /**
     * The refusal of a destination it cannot read or write.
     */
    private static function noSuchDestination(): Refusal
    {
        return new Refusal(RefusalCode::ChannelUnsupported, 'The destination cannot be written.', 'The recording transport keeps no such destination, or the text is longer than it holds.');
    }
}
