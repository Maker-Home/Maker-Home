<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\MessageTransportAbility;
use App\Support\Refusal;

/**
 * The calls of {@see MessageTransportAbility::PostsToDestinations} (docs/design.md MSG-12, SLK-1): a
 * message transport that posts to destinations lists the destinations a post may go to, so that a form can
 * offer each as a choice of its own.
 *
 * Which destinations those are is the plugin's own settings (INT-6), and the plugin names each as its
 * outside system names it. The core keeps none of them: it asks each time a form is drawn. A destination
 * the outside system no longer knows is left out. The outside system out of reach is a time-out, as every
 * call's is.
 */
interface MessageDestinations
{
    /** The most destinations it lists. */
    public const int MOST = 25;

    /**
     * List the destinations a post may go to, in the order of the plugin's settings, each once, at most
     * {@see MOST}. Each is a destination's id, as a message to it names it, and the name the outside system
     * gives it. Each chat channel carries its `descriptionMaxLength` where the transport keeps an
     * announcement in its description ({@see ChatChannelDescription}), and none where it does not.
     *
     * @return list<MessageDestination>|Refusal A refusal with code `unavailable` when the outside system
     *                                          cannot be asked now, or the plugin's settings are not
     *                                          complete.
     *
     * @throws PluginTimedOut When the outside system cannot be reached in time.
     */
    public function listDestinations(): array|Refusal;
}
