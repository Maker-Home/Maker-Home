<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Services\Notifications\NoticeValues;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;

/**
 * The notice that a session's attendance is due (docs/design.md EVT-24, NTF-1, NTF-3): each instructor of
 * an event whose attendance came due and was not submitted is told so once, caused by the hook
 * `session.attendanceDue`, with the class by its title and day and the address of its roster, where it is
 * submitted. It goes by the person's choice of channels, and may not be switched off entirely.
 */
final class AttendanceDueNotices
{
    /** An instructor is told the attendance of a class they teach is due. */
    public const string DUE = 'events.attendanceDue';

    /** The made-up values a preview and a test send are filled with. */
    public const array SAMPLES = [
        ...NoticeValues::SAMPLES,
        InstructorsOfAttendanceDue::CLASS_TITLE => 'Sample class',
        InstructorsOfAttendanceDue::DAY => 'the day it was held',
        InstructorsOfAttendanceDue::LINK => 'https://members.example.org/portal/teaching/h4Tq9ZsLw2RxK7nVb5McJp',
    ];

    /**
     * The notice, as the catalogue of notifications holds it.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $subject = 'Attendance for {class} is due';
        $body = 'Hello {name}. The attendance of {class} on {day} at {organization} has not been submitted, and it is due now. Please take it and submit it on the class\'s page: {link}';

        return [new NotificationEntry(
            key: self::DUE,
            hook: HookName::SessionAttendanceDue,
            receivers: InstructorsOfAttendanceDue::class,
            audience: Audience::Person,
            group: NotificationGroup::ClassesAndEvents,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: self::SAMPLES,
        )];
    }
}
