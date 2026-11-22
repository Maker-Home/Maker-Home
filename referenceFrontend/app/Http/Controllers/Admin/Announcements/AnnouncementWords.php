<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\Announcement;
use App\ApiClient\AnnouncementStatus;
use App\ApiClient\PostAnnouncementRequestChannels;
use App\Support\Admin\Words;

/**
 * The words the announcement screens say (docs/design.md MSG-12): a status and its badge, each place it
 * may be sent to as the form's ticks name it, each as the confirm says it, and who posted it. A value
 * this client does not know is said in words made from it.
 */
final class AnnouncementWords
{
    /** The statuses, by value, in the list's order. */
    public const array STATUSES = [
        'scheduled' => 'Scheduled',
        'current' => 'Current',
        'ended' => 'Ended',
    ];

    /** What the Homepage tick says under it: it cannot be unticked. */
    public const string ALWAYS_SHOWN = 'Always shown';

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
     * @param  PostAnnouncementRequestChannels  $channel  The channel.
     */
    public static function tick(PostAnnouncementRequestChannels $channel): string
    {
        return $channel === PostAnnouncementRequestChannels::Email ? self::EMAIL : self::TEXT;
    }

    /**
     * What the confirm says of each tick before anything is posted, in plain words: the homepage always,
     * then the website, each channel and each shared place ticked.
     *
     * @param  AnnouncementInput  $input  The form as it was sent.
     * @return list<string>
     */
    public static function confirmLines(AnnouncementInput $input): array
    {
        $lines = ['It is shown on the homepage to everyone who signs in.'];
        if ($input->onWebsite) {
            $lines[] = 'It is shown on the website to every visitor.';
        }
        foreach ($input->channels as $channel) {
            $lines[] = $channel === PostAnnouncementRequestChannels::Email
                ? 'It is sent by email to every member in good standing.'
                : 'It is sent by text to every member who agreed to texts.';
        }
        foreach ($input->places as $place) {
            $lines[] = 'It is posted to '.$place->name.' on '.$place->transport.'.';
        }

        return $lines;
    }
}
