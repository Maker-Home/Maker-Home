<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\Announcement;
use App\ApiClient\AnnouncementPersistentPlace;
use App\ApiClient\AnnouncementStatus;
use App\ApiClient\AnnouncementWebsiteVisibility;
use App\ApiClient\ClosureAnnouncementInputChannels;
use App\ApiClient\PersistentPlaceState;
use App\ApiClient\PersistentPlaceWait;
use App\Support\Admin\Words;

/**
 * The words the announcement screens say (docs/design.md MSG-12): a status and its badge, who sees it on
 * the website, each place it may be sent to or kept in as the form's ticks name it, each as the confirm
 * says it, where each persistent place stands with its badge, and who posted it. A value this client does
 * not know is said in words made from it.
 */
final class AnnouncementWords
{
    /** The statuses, by value, in the list's order. */
    public const array STATUSES = [
        'scheduled' => 'Scheduled',
        'current' => 'Current',
        'ended' => 'Ended',
    ];

    /** The website's choices, by value, in the form's order. */
    public const array WEBSITE = [
        'everyone' => 'Everyone',
        'signedIn' => 'Signed in only',
    ];

    /** What an ended announcement's Edit and Retire say. */
    public const string ENDED = 'It has ended.';

    /** What a persistent place says where someone changed it. */
    public const string CHANGED = 'Changed by someone; left as it is';

    /** The email tick. */
    public const string EMAIL = 'Email: members in good standing';

    /** The text tick. */
    public const string TEXT = 'Text: members who agreed to texts';

    /** What Retire's confirm says. */
    public const string RETIRE = 'It is taken off the homes. What was sent stays sent.';

    /**
     * A status in words.
     *
     * @param  AnnouncementStatus|string  $status  The status, or the text of one this client does not know.
     */
    public static function status(AnnouncementStatus|string $status): string
    {
        $value = $status instanceof AnnouncementStatus ? $status->value : $status;

        return self::STATUSES[$value] ?? Words::of($value);
    }

    /**
     * The badge's classes for a status.
     *
     * @param  AnnouncementStatus|string  $status  The status.
     */
    public static function badge(AnnouncementStatus|string $status): string
    {
        return $status === AnnouncementStatus::Current ? 'badge bg-success-lt' : 'badge bg-secondary-lt';
    }

    /**
     * Who sees it on the website, in words.
     *
     * @param  AnnouncementWebsiteVisibility|string  $visibility  The choice, or the text of one this client does not know.
     */
    public static function website(AnnouncementWebsiteVisibility|string $visibility): string
    {
        $value = $visibility instanceof AnnouncementWebsiteVisibility ? $visibility->value : $visibility;

        return self::WEBSITE[$value] ?? Words::of($value);
    }

    /**
     * A persistent place as the form's tick names it.
     *
     * @param  string  $name  The place's name.
     * @param  int  $most  The most characters the place holds.
     */
    public static function persistentTick(string $name, int $most): string
    {
        return $name.' description (added after what it holds, '.number_format($most).' characters in all)';
    }

    /**
     * Where an announcement stands at a persistent place, in words; a change someone made wins over the state.
     *
     * @param  AnnouncementPersistentPlace  $place  The place, as readAnnouncement answers it.
     */
    public static function persistentPlaceState(AnnouncementPersistentPlace $place): string
    {
        if ($place->changedInBetween) {
            return self::CHANGED;
        }

        return match ($place->state) {
            PersistentPlaceState::Waiting => match ($place->waitingFor) {
                PersistentPlaceWait::Start => 'Waiting for the start',
                PersistentPlaceWait::Room => 'No room in the place',
                PersistentPlaceWait::Plugin => 'Waiting: the plugin is off',
                default => 'Waiting',
            },
            PersistentPlaceState::Shown => 'Shown',
            PersistentPlaceState::TakenDown => 'Taken down',
            PersistentPlaceState::Failed => $place->failureReason === null ? 'Failed' : 'Failed: '.$place->failureReason,
            default => Words::of($place->state),
        };
    }

    /**
     * The badge's classes for where an announcement stands at a persistent place: shown green, failed red,
     * changed by someone yellow, the rest grey.
     *
     * @param  AnnouncementPersistentPlace  $place  The place.
     */
    public static function persistentPlaceBadge(AnnouncementPersistentPlace $place): string
    {
        if ($place->changedInBetween) {
            return 'badge bg-warning-lt';
        }

        return match ($place->state) {
            PersistentPlaceState::Shown => 'badge bg-success-lt',
            PersistentPlaceState::Failed => 'badge bg-danger-lt',
            default => 'badge bg-secondary-lt',
        };
    }

    /**
     * Whether a persistent place waits for the job's next run, so the page reads it again.
     *
     * @param  AnnouncementPersistentPlace  $place  The place.
     */
    public static function waitsForNextRun(AnnouncementPersistentPlace $place): bool
    {
        return $place->state === PersistentPlaceState::Waiting && $place->waitingFor === PersistentPlaceWait::NextRun && ! $place->changedInBetween;
    }

    /**
     * Who posted it: the person by name, or an integration key.
     *
     * @param  Announcement  $announcement  The announcement.
     * @return ?string Null where the caller is shown neither.
     */
    public static function postedBy(Announcement $announcement): ?string
    {
        if ($announcement->postedBy !== null) {
            return $announcement->postedBy->name;
        }

        return $announcement->postedByIntegrationKeyId !== null ? 'An integration key' : null;
    }

    /**
     * The tick of a channel, as the form names it.
     *
     * @param  ClosureAnnouncementInputChannels  $channel  The channel.
     */
    public static function tick(ClosureAnnouncementInputChannels $channel): string
    {
        return $channel === ClosureAnnouncementInputChannels::Email ? self::EMAIL : self::TEXT;
    }

    /**
     * What the confirm says before anything is posted, in plain words: when it is shown, who sees it on
     * the website, then each channel, each shared place and each persistent place ticked.
     *
     * @param  AnnouncementInput  $input  The form as it was sent.
     * @param  ?string  $starts  Its start as a page shows it; null for now.
     * @param  string  $ends  Its end as a page shows it.
     * @return list<string>
     */
    public static function confirmLines(AnnouncementInput $input, ?string $starts, string $ends): array
    {
        $lines = [
            $starts === null ? 'It is shown from now until '.$ends.'.' : 'It is shown from '.$starts.' until '.$ends.'.',
            $input->websiteVisibility === AnnouncementWebsiteVisibility::Everyone
                ? 'It is shown on the website to everyone, visitors included.'
                : 'It is shown on the website to everyone signed in.',
        ];
        foreach ($input->channels as $channel) {
            $lines[] = $channel === ClosureAnnouncementInputChannels::Email
                ? 'It is sent by email to every member in good standing.'
                : 'It is sent by text to every member who agreed to texts.';
        }
        foreach ($input->places as $place) {
            $lines[] = 'It is posted to '.$place->name.' on '.$place->transport.'.';
        }
        foreach ($input->persistentPlaces as $place) {
            $lines[] = 'It is kept in '.$place->name.' description on '.$place->transport.' until it ends.';
        }

        return $lines;
    }
}
