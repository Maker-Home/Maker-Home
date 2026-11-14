<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Enums\Notifications\Channel;
use App\Enums\Notifications\TextNotice;

/**
 * The guard that only the notices D94 names go by text (docs/design.md MSG-9, D94, decision 49): asked of
 * the whole catalogue once every part has booted, and the application stops at its start while a
 * notification of any other key names the text channel. The decider of channels refuses such a text as
 * well, so a notice that slipped past is still never texted.
 */
final readonly class TextNoticeGuard
{
    /**
     * What is wrong in the catalogue, one line for each notification that may not go by text and names
     * it; empty when nothing is.
     *
     * @param  NotificationCatalogue  $catalogue  The catalogue.
     * @return list<string>
     */
    public static function problems(NotificationCatalogue $catalogue): array
    {
        $problems = [];
        foreach ($catalogue->all() as $entry) {
            if ($entry->uses(Channel::Text) && ! TextNotice::allows($entry->key)) {
                $problems[] = "The notification {$entry->key} names the text channel, which only the notices D94 names may use.";
            }
        }

        return $problems;
    }
}
