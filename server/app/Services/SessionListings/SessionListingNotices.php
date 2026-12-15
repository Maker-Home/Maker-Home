<?php

declare(strict_types=1);

namespace App\Services\SessionListings;

use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;

/**
 * The posts of a session to a destination (docs/design.md EVT-13, EVT-38, SLK-5): a message transport is
 * one more destination a session is posted to, and since it cannot change what it posted, each call of its listing
 * is a post of its own, to the destinations an admin set on that post at that transport. Each names
 * nobody, since nothing personal goes to a destination (SLK-9): the session's title, when it is, where it is
 * and the link to its page. Sent by the listing's own job ({@see SessionListingRun}), caused by no hook.
 */
final readonly class SessionListingNotices
{
    /** A published session, posted. */
    public const string POSTED = 'events.sessionPosted';

    /** A published session that changed, posted again. */
    public const string CHANGED = 'events.sessionChanged';

    /** A published session that was canceled. */
    public const string CANCELED = 'events.sessionCanceled';

    /** The parameter of the session's title. */
    public const string TITLE = 'title';

    /** The parameter of when it is, in words. */
    public const string WHEN = 'when';

    /** The parameter of where it is, in words. */
    public const string PLACE = 'destination';

    /** The parameter of the link to its page. */
    public const string LINK = 'link';

    /** Made-up values for a preview and a test send. */
    private const array SAMPLES = [
        self::TITLE => 'Sample event',
        self::WHEN => 'Saturday 4 May at 6:00 pm',
        self::PLACE => 'Sample area',
        self::LINK => 'https://members.example.org/sessions/h4Tq9ZsLw2RxK7nVb5McJp',
    ];

    /**
     * The three, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::entry(self::POSTED, '{title}, {when}, {destination}. {link}', self::SAMPLES),
            self::entry(self::CHANGED, 'Changed: {title}, {when}, {destination}. {link}', self::SAMPLES),
            self::entry(self::CANCELED, 'Canceled: {title}, {when}. {link}', [self::TITLE => self::SAMPLES[self::TITLE], self::WHEN => self::SAMPLES[self::WHEN], self::LINK => self::SAMPLES[self::LINK]]),
        ];
    }

    /**
     * One post to a destination, at once, caused by no hook.
     *
     * @param  string  $key  Its key.
     * @param  string  $body  Its default short wording.
     * @param  array<string, string>  $samples  Its made-up values.
     */
    private static function entry(string $key, string $body, array $samples): NotificationEntry
    {
        return new NotificationEntry(
            key: $key,
            hook: null,
            receivers: null,
            audience: Audience::Channel,
            channels: [Channel::ChatChannel],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::short($body)],
            samples: $samples,
        );
    }
}
