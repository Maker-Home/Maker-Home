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
 * Which destinations those are is the transport's own, such as the chat channels its app sees. The plugin
 * names each as its outside system names it. The core keeps none of them: it asks each time a form is
 * drawn. The outside system out of reach is a time-out, as every call's is.
 */
interface MessageDestinations
{
    /** The most destinations a transport lists: the read limit of the list, which says where it holds more. */
    public const int MOST_LISTED = 2000;

    /**
     * List the destinations a post may go to, each once, at most {@see MOST_LISTED}, and whether the outside
     * system holds more. Each is a destination's id, as a message to it names it, and the name the outside
     * system gives it. Each chat channel carries its `descriptionMaxLength` where the transport keeps an
     * announcement in its description ({@see ChatChannelDescription}), and none where it does not.
     *
     * @return MessageDestinationList|Refusal A refusal with code `unavailable` when the outside system cannot
     *                                        be asked now, or the plugin's settings are not complete.
     *
     * @throws PluginTimedOut When the outside system cannot be reached in time.
     */
    public function listDestinations(): MessageDestinationList|Refusal;
}
