<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\MessageTransportAbility;
use App\Support\Refusal;

/**
 * The calls of {@see MessageTransportAbility::KeepsPersistentPlaces} (docs/design.md MSG-12): a message
 * transport that keeps an announcement in a persistent place reads the text the place holds and writes a
 * text there.
 *
 * A persistent place is a part of a shared place that the transport rewrites, such as a channel's
 * description. The places that have one are those {@see SharedPlacePoster::listPostPlaces()} lists with
 * a `persistentMost`, the most characters the part holds. Both calls take and answer plain text, exactly
 * what a person reads, and the transport does its own product's escaping both ways (MSG-1). The core
 * compares and decides what the place is to hold; the transport only reads and writes. A text read and
 * written back leaves the place as it was.
 */
interface PersistentPlaceKeeper
{
    /**
     * Read the text the place's persistent part holds now.
     *
     * @param  string  $place  The place's id, as a message to it names it.
     * @return string|Refusal The text, as a person reads it; the empty string where the part holds none. A
     *                        refusal with code `noWorkingChannel` for a place it cannot read or does not
     *                        list with a `persistentMost`; `unavailable` when the outside system cannot be
     *                        asked now.
     *
     * @throws PluginTimedOut When the outside system cannot be reached in time.
     */
    public function readPersistentPlace(string $place): string|Refusal;

    /**
     * Write a text in place of what the place's persistent part holds. The core never hands it more
     * characters than the place's `persistentMost`.
     *
     * @param  string  $place  The place's id, as a message to it names it.
     * @param  string  $text  The whole text the part is to hold, as a person reads it.
     * @return string|Refusal The text exactly as a {@see readPersistentPlace()} straight after would answer
     *                        it, which the core compares later reads with. A refusal with code
     *                        `noWorkingChannel` for a place it cannot write, does not list with a
     *                        `persistentMost`, or a text the outside system does not take; `unavailable`
     *                        when the outside system cannot be asked now.
     *
     * @throws PluginTimedOut When the outside system cannot be reached in time.
     */
    public function writePersistentPlace(string $place, string $text): string|Refusal;
}
