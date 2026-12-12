<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Contracts\Capabilities\ChatChannelDescription;
use App\Contracts\Capabilities\MessageDestination;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * A {@see RecordingTransport} that also keeps persistent places (docs/design.md MSG-12): each place the
 * test gives a text in the outbox is listed with the most characters the outbox names, and its text is read
 * and written there, every call recorded in order. While the test sets a refusal, every read and write
 * answers it. A text written passes through what the test gives, as an outside system that normalizes it,
 * and is answered as it is then kept, unless the test makes the answer of a write that landed lost. A
 * place the test gave no text, or a text longer than the most, is refused as an outside system refuses a
 * place it cannot write.
 */
final readonly class RecordingPersistentTransport extends RecordingTransport implements ChatChannelDescription
{
    /**
     * The places the test names, with each persistent place listed with its most, after them.
     *
     * @return list<MessageDestination>|Refusal
     *
     * @throws \RuntimeException When the test makes it throw.
     */
    #[\Override]
    public function listDestinations(): array|Refusal
    {
        $places = parent::listDestinations();
        if ($places instanceof Refusal || $this->outbox->destinationsAnswer !== null) {
            return $places;
        }
        $listed = [];
        foreach ($places as $place) {
            $listed[$place->id] = array_key_exists($place->id, $this->outbox->persistent) ? new MessageDestination($place->id, $place->name, $place->private, $this->outbox->descriptionMaxLength) : $place;
        }
        foreach (array_keys($this->outbox->persistent) as $place) {
            $listed[$place] ??= new MessageDestination($place, 'Name of '.$place, false, $this->outbox->descriptionMaxLength);
        }

        return array_values($listed);
    }

    /**
     * The text a persistent place holds.
     *
     * @param  string  $channelId  The chat channel's id.
     */
    #[\Override]
    public function getDescription(string $channelId): string|Refusal
    {
        $this->outbox->persistentReads[] = $channelId;
        if ($this->outbox->persistentRefusal !== null) {
            return $this->outbox->persistentRefusal;
        }

        return $this->outbox->persistent[$channelId] ?? self::noSuchPlace();
    }

    /**
     * Write a text in a persistent place, and answer it as it is then kept.
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  string  $text  The text.
     */
    #[\Override]
    public function setDescription(string $channelId, string $text): string|Refusal
    {
        $this->outbox->persistentWrites[] = ['place' => $channelId, 'text' => $text];
        if ($this->outbox->persistentRefusal !== null) {
            return $this->outbox->persistentRefusal;
        }
        if (! array_key_exists($channelId, $this->outbox->persistent) || mb_strlen($text) > $this->outbox->descriptionMaxLength) {
            return self::noSuchPlace();
        }
        $kept = $this->outbox->persistentNormalize === null ? $text : ($this->outbox->persistentNormalize)($text);
        $this->outbox->persistent[$channelId] = $kept;

        return $this->outbox->persistentWriteLost ?? $kept;
    }

    /**
     * The refusal of a place it cannot read or write.
     */
    private static function noSuchPlace(): Refusal
    {
        return new Refusal(RefusalCode::ChannelUnsupported, 'The place cannot be written.', 'The recording transport keeps no such place, or the text is longer than it holds.');
    }
}
