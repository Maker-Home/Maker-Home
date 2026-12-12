<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\Announcement;
use App\ApiClient\AnnouncementChannel;
use App\ApiClient\AnnouncementPin;
use App\ApiClient\AnnouncementStatus;
use App\ApiClient\AnnouncementWebsiteVisibility;
use App\ApiClient\PinState;
use App\ApiClient\PinWait;
use App\Enums\Tone;
use App\Support\Admin\Words;

/**
 * The words the announcement screens say (docs/design.md MSG-12): a status and its badge, who sees it on
 * the website, each destination it may be sent to or kept in as the form's ticks name it, each as the confirm
 * says it, where each pinned destination stands with its badge, and who posted it. A value this client does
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

    /** What a pinned destination says where someone changed it. */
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
     * The tone of a status.
     *
     * @param  AnnouncementStatus|string  $status  The status.
     */
    public static function tone(AnnouncementStatus|string $status): Tone
    {
        return $status === AnnouncementStatus::Current ? Tone::Success : Tone::Neutral;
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
     * A pinned destination as the form's tick names it.
     *
     * @param  string  $name  The destination's name.
     * @param  int  $most  The most characters the destination holds.
     */
    public static function pinTick(string $name, int $most): string
    {
        return $name.' description (added after what it holds, '.number_format($most).' characters in all)';
    }

    /**
     * Where an announcement stands at a pinned destination, in words; a change someone made wins over the state.
     *
     * @param  AnnouncementPin  $destination  The destination, as readAnnouncement answers it.
     */
    public static function pinState(AnnouncementPin $destination): string
    {
        if ($destination->changedInBetween) {
            return self::CHANGED;
        }

        return match ($destination->state) {
            PinState::Waiting => match ($destination->waitingFor) {
                PinWait::Start => 'Waiting for the start',
                PinWait::Room => 'No room in the destination',
                PinWait::Plugin => 'Waiting: the plugin is off',
                default => 'Waiting',
            },
            PinState::Shown => 'Shown',
            PinState::TakenDown => 'Taken down',
            PinState::Failed => $destination->failureReason === null ? 'Failed' : 'Failed: '.$destination->failureReason,
            default => Words::of($destination->state),
        };
    }

    /**
     * The tone of the status for where an announcement stands at a pinned destination: shown green, failed red,
     * changed by someone yellow, the rest grey.
     *
     * @param  AnnouncementPin  $destination  The destination.
     */
    public static function pinTone(AnnouncementPin $destination): Tone
    {
        if ($destination->changedInBetween) {
            return Tone::Warning;
        }

        return match ($destination->state) {
            PinState::Shown => Tone::Success,
            PinState::Failed => Tone::Danger,
            default => Tone::Neutral,
        };
    }

    /**
     * Who posted it: the person by name, or the integration key by its name.
     *
     * @param  Announcement  $announcement  The announcement.
     * @return ?string Null where the caller is shown neither.
     */
    public static function postedBy(Announcement $announcement): ?string
    {
        if ($announcement->postedBy !== null) {
            return $announcement->postedBy->name;
        }

        return $announcement->postedByIntegrationKey?->name;
    }

    /**
     * The tick of a channel, as the form names it.
     *
     * @param  AnnouncementChannel  $channel  The channel.
     */
    public static function tick(AnnouncementChannel $channel): string
    {
        return $channel === AnnouncementChannel::Email ? self::EMAIL : self::TEXT;
    }

    /**
     * What the confirm says before anything is posted, in plain words: when it is shown, who sees it on
     * the website, then each channel, each destination and each pinned destination ticked.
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
            $lines[] = $channel === AnnouncementChannel::Email
                ? 'It is sent by email to every member in good standing.'
                : 'It is sent by text to every member who agreed to texts.';
        }
        foreach ($input->destinations as $destination) {
            $lines[] = 'It is posted to '.$destination->name.' on '.$destination->transport.'.';
        }
        foreach ($input->pinnedDestinations as $destination) {
            $lines[] = 'It is kept in '.$destination->name.' description on '.$destination->transport.' until it ends.';
        }

        return $lines;
    }
}
