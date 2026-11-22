<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Contracts\Capabilities\MessagePlace;
use App\Contracts\Capabilities\PersistentPlaceKeeper;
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
final readonly class RecordingPersistentTransport extends RecordingTransport implements PersistentPlaceKeeper
{
    /**
     * The places the test names, with each persistent place listed with its most, after them.
     *
     * @return list<MessagePlace>|Refusal
     *
     * @throws \RuntimeException When the test makes it throw.
     */
    #[\Override]
    public function listPostPlaces(): array|Refusal
    {
        $places = parent::listPostPlaces();
        if ($places instanceof Refusal || $this->outbox->postPlacesAnswer !== null) {
            return $places;
        }
        $listed = [];
        foreach ($places as $place) {
            $listed[$place->place] = array_key_exists($place->place, $this->outbox->persistent) ? new MessagePlace($place->place, $place->name, $place->private, $this->outbox->persistentMost) : $place;
        }
        foreach (array_keys($this->outbox->persistent) as $place) {
            $listed[$place] ??= new MessagePlace($place, 'Name of '.$place, false, $this->outbox->persistentMost);
        }

        return array_values($listed);
    }

    /**
     * The text a persistent place holds.
     *
     * @param  string  $place  The place's id.
     */
    #[\Override]
    public function readPersistentPlace(string $place): string|Refusal
    {
        $this->outbox->persistentReads[] = $place;
        if ($this->outbox->persistentRefusal !== null) {
            return $this->outbox->persistentRefusal;
        }

        return $this->outbox->persistent[$place] ?? self::noSuchPlace();
    }

    /**
     * Write a text in a persistent place, and answer it as it is then kept.
     *
     * @param  string  $place  The place's id.
     * @param  string  $text  The text.
     */
    #[\Override]
    public function writePersistentPlace(string $place, string $text): string|Refusal
    {
        $this->outbox->persistentWrites[] = ['place' => $place, 'text' => $text];
        if ($this->outbox->persistentRefusal !== null) {
            return $this->outbox->persistentRefusal;
        }
        if (! array_key_exists($place, $this->outbox->persistent) || mb_strlen($text) > $this->outbox->persistentMost) {
            return self::noSuchPlace();
        }
        $kept = $this->outbox->persistentNormalize === null ? $text : ($this->outbox->persistentNormalize)($text);
        $this->outbox->persistent[$place] = $kept;

        return $this->outbox->persistentWriteLost ?? $kept;
    }

    /**
     * The refusal of a place it cannot read or write.
     */
    private static function noSuchPlace(): Refusal
    {
        return new Refusal(RefusalCode::NoWorkingChannel, 'The place cannot be written.', 'The recording transport keeps no such place, or the text is longer than it holds.');
    }
}
