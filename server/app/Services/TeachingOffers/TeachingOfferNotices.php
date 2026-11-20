<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\Receivers\RoleHoldersOfEntry;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;
use App\Support\Permissions\StartingRoles;

/**
 * The notices of a teacher being needed and of offers to teach (docs/design.md EVT-18, W-51, NTF-1, NTF-5):
 * each of a course's instructors is told when the course begins to need a teacher, with how many people
 * want it, and when a class of it is coming with no instructor, and each is posted, with the same facts, to
 * the channels an admin chose (SLK-5, SLK-8), with the link to the Teaching page and no person's name; the
 * events role is told of each new offer; the instructor is told when their offer is accepted, with the
 * class, or declined, with the reason. The
 * notice to the events role of a class still without an instructor close to its start is
 * {@see TeacherNeededWarning}'s. None names a person who asked for a course, or carries a secret.
 */
final readonly class TeachingOfferNotices
{
    /** A course needs a teacher, told to its instructors. */
    public const string COURSE_NEEDS_TEACHER = 'course.teacherNeeded';

    /** A class has no instructor, told to its course's instructors. */
    public const string CLASS_NEEDS_TEACHER = 'event.teacherNeeded';

    /** A course needs a teacher, posted to a channel. */
    public const string COURSE_NEEDS_TEACHER_TO_CHANNEL = 'course.teacherNeededToChannel';

    /** A class has no instructor, posted to a channel. */
    public const string CLASS_NEEDS_TEACHER_TO_CHANNEL = 'event.teacherNeededToChannel';

    /** An instructor offered to teach, told to the events role. */
    public const string OFFERED = 'teachingOffer.created';

    /** An offer was accepted, told to its instructor. */
    public const string ACCEPTED = 'teachingOffer.accepted';

    /** An offer was declined, told to its instructor. */
    public const string DECLINED = 'teachingOffer.declined';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = [
        ...NoticeValues::SAMPLES,
        TeacherNeededValues::COURSE => 'Sample course',
        TeacherNeededValues::WANTED => '4',
        TeacherNeededValues::CLASS_TITLE => 'Sample class',
        TeacherNeededValues::DAY => 'Saturday, May 4, 2030',
        TeacherNeededValues::LINK => 'https://members.example.org/portal/teaching',
        InstructorOfTeachingOffer::START => 'Saturday 4 May at 6:00 pm',
        InstructorOfTeachingOffer::REASON => 'Another instructor is teaching it.',
    ];

    /**
     * The seven, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     *
     * @throws \LogicException When the events role is no starting role with a key.
     */
    public static function entries(): array
    {
        return [
            self::toInstructor(self::COURSE_NEEDS_TEACHER, HookName::CourseTeacherNeeded, InstructorsOfTeacherNeeded::class, true, '{course} needs a teacher', '{wanted} people want {course}, and no class of it is scheduled. You are one of its instructors. Offer to teach it, with the dates you can: {link}'),
            self::toInstructor(self::CLASS_NEEDS_TEACHER, HookName::EventTeacherNeeded, InstructorsOfTeacherNeeded::class, true, '{class} needs a teacher', '{class} on {day} has no instructor. You are one of the instructors of {course}. Offer to teach it: {link}'),
            self::toChannel(self::COURSE_NEEDS_TEACHER_TO_CHANNEL, HookName::CourseTeacherNeeded, '{course} needs a teacher: {wanted} people want it and no class of it is scheduled. Instructors of {course} can offer to teach: {link}'),
            self::toChannel(self::CLASS_NEEDS_TEACHER_TO_CHANNEL, HookName::EventTeacherNeeded, '{class} on {day} has no instructor yet. Instructors of {course} can offer to teach it: {link}'),
            new NotificationEntry(
                key: self::OFFERED,
                hook: HookName::TeachingOfferCreated,
                receivers: RoleHoldersOfEntry::class,
                audience: Audience::Role,
                channels: [Channel::Email, Channel::ChatDirectMessage],
                canBeTurnedOff: true,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [
                    Wording::long('{person} offered to teach', 'Hello {name}. {person} offered to teach at {organization}. Find it among the offers to teach: {record}'),
                    Wording::short('{person} offered to teach. Find it among the offers to teach: {record}'),
                ],
                samples: [...NoticeValues::SAMPLES, RoleHoldersOfEntry::PERSON => 'Another Person', RoleHoldersOfEntry::RECORD => 'Sample course (h4Tq9ZsLw2RxK7nVb5McJp)'],
                startingRoleKeys: [StartingRoles::keyOf(StartingRoles::EVENTS) ?? throw new \LogicException('The events role is a starting role with a key.')],
                typedParameters: [...NoticeValues::TYPED, RoleHoldersOfEntry::PERSON => 'An instructor'],
                namesRecord: 'teachingOfferId',
            ),
            self::toInstructor(self::ACCEPTED, HookName::TeachingOfferAccepted, InstructorOfTeachingOffer::class, false, 'Your offer to teach {course} was accepted', 'Hello {name}. Your offer to teach {course} was accepted. You teach {class}, starting {start}.'),
            self::toInstructor(self::DECLINED, HookName::TeachingOfferDeclined, InstructorOfTeachingOffer::class, false, 'Your offer to teach {course} was declined', 'Hello {name}. Your offer to teach {course} was declined. {reason}'),
        ];
    }

    /**
     * One notice to instructors, caused by a hook, by email or a chat direct message.
     *
     * @param  string  $key  Its key.
     * @param  HookName  $hook  The hook that causes it.
     * @param  class-string<InstructorsOfTeacherNeeded|InstructorOfTeachingOffer>  $receivers  Who it tells.
     * @param  bool  $canBeTurnedOff  Whether a person may switch it off.
     * @param  string  $subject  Its email's subject.
     * @param  string  $body  Its words.
     */
    private static function toInstructor(string $key, HookName $hook, string $receivers, bool $canBeTurnedOff, string $subject, string $body): NotificationEntry
    {
        $named = [];
        preg_match_all('/\{([a-zA-Z]+)\}/', $subject.' '.$body, $named);

        return new NotificationEntry(
            key: $key,
            hook: $hook,
            receivers: $receivers,
            audience: Audience::Person,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: $canBeTurnedOff,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: array_intersect_key(self::SAMPLES, array_flip($named[1])),
            typedParameters: array_intersect_key(NoticeValues::TYPED, array_flip($named[1])),
        );
    }

    /**
     * One post to the channels an admin chose, caused by a hook, in its short wording alone; a person
     * cannot turn it off, since it tells nobody in particular.
     *
     * @param  string  $key  Its key.
     * @param  HookName  $hook  The hook that causes it.
     * @param  string  $body  Its words.
     */
    private static function toChannel(string $key, HookName $hook, string $body): NotificationEntry
    {
        $named = [];
        preg_match_all('/\{([a-zA-Z]+)\}/', $body, $named);

        return new NotificationEntry(
            key: $key,
            hook: $hook,
            receivers: TeacherNeededPlaces::class,
            audience: Audience::Channel,
            channels: [Channel::ChatChannel],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::short($body)],
            samples: array_intersect_key(self::SAMPLES, array_flip($named[1])),
            typedParameters: array_intersect_key(NoticeValues::TYPED, array_flip($named[1])),
        );
    }
}
