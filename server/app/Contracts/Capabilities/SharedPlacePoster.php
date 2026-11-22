<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\MessageTransportAbility;
use App\Support\Refusal;

/**
 * The calls of {@see MessageTransportAbility::ToSharedPlace} (docs/design.md MSG-12, SLK-1): a message
 * transport that posts to shared places lists the places a post may go to, so that a form can offer each
 * as a choice of its own.
 *
 * Which places those are is the plugin's own settings (INT-6), and the plugin names each as its outside
 * system names it. The core keeps none of them: it asks each time a form is drawn. A place the outside
 * system no longer knows is left out. The outside system out of reach is a time-out, as every call's is.
 */
interface SharedPlacePoster
{
    /** The most places it lists. */
    public const int MOST = 25;

    /**
     * The shared places a post may go to, in the order of the plugin's settings, each once, at most
     * {@see MOST}. Each is a place's id, as a message to it names it, and the name the outside system
     * gives it. Each place carries its `persistentMost` where the transport keeps an announcement in its
     * persistent part ({@see PersistentPlaceKeeper}), and none where it does not.
     *
     * @return list<MessagePlace>|Refusal A refusal with code `unavailable` when the outside system cannot
     *                                    be asked now, or the plugin's settings are not complete.
     *
     * @throws PluginTimedOut When the outside system cannot be reached in time.
     */
    public function listPostPlaces(): array|Refusal;
}
