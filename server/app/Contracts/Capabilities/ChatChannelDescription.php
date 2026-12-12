<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\MessageTransportAbility;
use App\Support\Refusal;

/**
 * The calls of {@see MessageTransportAbility::ManagesChatChannelDescriptions} (docs/design.md MSG-12): a
 * message transport that keeps an announcement in a chat channel's description gets the text the
 * description holds and sets a text there.
 *
 * The chat channels that have one are those {@see MessageDestinations::listDestinations()} lists with a
 * `descriptionMaxLength`, the most characters the description holds. Both calls take and answer plain
 * text, exactly what a person reads, and the transport does its own product's escaping both ways (MSG-1).
 * The core compares and decides what the description is to hold; the transport only gets and sets it. A
 * text got and set back leaves the description as it was.
 */
interface ChatChannelDescription
{
    /**
     * Get the text the chat channel's description holds now.
     *
     * @param  string  $channelId  The chat channel's id, as a message to it names it.
     * @return string|Refusal The text, as a person reads it; the empty string where the description holds
     *                        none. A refusal with code `channelUnsupported` for a chat channel it cannot read
     *                        or does not list with a `descriptionMaxLength`; `unavailable` when the outside
     *                        system cannot be asked now.
     *
     * @throws PluginTimedOut When the outside system cannot be reached in time.
     */
    public function getDescription(string $channelId): string|Refusal;

    /**
     * Set a text in place of what the chat channel's description holds. The core never hands it more
     * characters than the chat channel's `descriptionMaxLength`.
     *
     * @param  string  $channelId  The chat channel's id, as a message to it names it.
     * @param  string  $text  The whole text the description is to hold, as a person reads it.
     * @return string|Refusal The text exactly as a {@see getDescription()} straight after would answer it,
     *                        which the core compares later reads with. A refusal with code
     *                        `channelUnsupported` for a chat channel it cannot write, does not list with a
     *                        `descriptionMaxLength`, or a text the outside system does not take;
     *                        `unavailable` when the outside system cannot be asked now.
     *
     * @throws PluginTimedOut When the outside system cannot be reached in time.
     */
    public function setDescription(string $channelId, string $text): string|Refusal;
}
