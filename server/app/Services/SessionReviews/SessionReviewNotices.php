<?php

declare(strict_types=1);

namespace App\Services\SessionReviews;

use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationSequence;
use App\Support\Notifications\SequenceStep;
use App\Support\Notifications\Wording;

/**
 * The notice that asks a person for a review of a class they came to (docs/design.md EVT-47, NTF-1, NTF-4):
 * `registration.reviewAsked`, sent by the sequence of the same key that each review starts. Its first
 * step goes at once by email, and its second, the one reminder, three days after by email and a direct chat
 * message; each first asks that the review is still open and unanswered ({@see SessionReviewStillOpen}), so a
 * person who answered, or whose review closed, is told nothing more. The admins change the days and the
 * channels as any sequence's, and a sequence of one step sends no reminder. It is about the person's own
 * registration, so it cannot be switched off entirely (NTF-3). Each message carries a single-purpose link
 * that opens that one review ({@see SessionReviewLinks}), made in the worker that sends it, and the class, its
 * day and the day the review closes.
 */
final readonly class SessionReviewNotices
{
    /** The notice, and the sequence that sends it. */
    public const string ASKED = 'registration.reviewAsked';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = ['name' => 'Sample Person', 'class' => 'Sample class', 'day' => 'Saturday 4 May', 'closesOn' => 'Saturday 18 May', 'link' => 'https://members.example.org/sessionReviews/open?secret=sample', 'sessionReviewId' => 'h4Tq9ZsLw2RxK7nVb5McJp'];

    /**
     * The notice, as the catalogue of notifications holds it.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $subject = 'How was {class}?';
        $long = 'Hello {name}. Thank you for coming to {class} on {day}. Please tell us how it went: {link} It takes a minute, every question is optional, and the review closes on {closesOn}. You can add up to five pictures you took at the class.';
        $short = 'How was {class} on {day}? Please tell us: {link}';

        return [new NotificationEntry(
            key: self::ASKED,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            group: NotificationGroup::ClassesAndEvents,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $long), Wording::short($short)],
            samples: self::SAMPLES,
            secretParameters: ['link'],
            reason: SessionReviewStillOpen::class,
            alwaysCarried: ['sessionReviewId'],
        )];
    }

    /**
     * The sequence that asks for a review: at once by email, and the one reminder three days after.
     *
     * @return list<NotificationSequence>
     */
    public static function sequences(): array
    {
        return [
            new NotificationSequence(self::ASKED, ReviewAskedReceivers::class, [
                new SequenceStep(0, self::ASKED, [Channel::Email]),
                new SequenceStep(3, self::ASKED, [Channel::Email, Channel::ChatDirectMessage]),
            ]),
        ];
    }
}
