<?php

declare(strict_types=1);

namespace App\Services\InstructorApplications;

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
 * The notices of instructor applications (docs/design.md EVT-41, NTF-1, NTF-5): the events role is told of
 * each new application, and the person is told when theirs is accepted, with the link to their Teaching
 * page, or declined, with the reason; neither of those can be turned off. None carries a secret.
 */
final readonly class InstructorApplicationNotices
{
    /** A person applied to teach, told to the events role. */
    public const string CREATED = 'instructorApplication.created';

    /** An application was accepted, told to its person. */
    public const string ACCEPTED = 'instructorApplication.accepted';

    /** An application was declined, told to its person. */
    public const string DECLINED = 'instructorApplication.declined';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = [
        ...NoticeValues::SAMPLES,
        PersonOfInstructorApplication::COURSE => 'Sample course',
        PersonOfInstructorApplication::LINK => 'https://members.example.org/portal/teaching',
        PersonOfInstructorApplication::REASON => 'We need someone who has used the machine for a year.',
    ];

    /**
     * The three, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     *
     * @throws \LogicException When the events role is no starting role with a key.
     */
    public static function entries(): array
    {
        return [
            new NotificationEntry(
                key: self::CREATED,
                hook: HookName::InstructorApplicationCreated,
                receivers: RoleHoldersOfEntry::class,
                audience: Audience::Role,
                channels: [Channel::Email, Channel::ChatDirectMessage],
                canBeTurnedOff: true,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [
                    Wording::long('{person} applied to teach', 'Hello {name}. {person} applied to teach a course at {organization}. Find it among the instructor applications: {record}'),
                    Wording::short('{person} applied to teach. Find it among the instructor applications: {record}'),
                ],
                samples: [...NoticeValues::SAMPLES, RoleHoldersOfEntry::PERSON => 'Another Person', RoleHoldersOfEntry::RECORD => 'Sample course (h4Tq9ZsLw2RxK7nVb5McJp)'],
                startingRoleKeys: [StartingRoles::keyOf(StartingRoles::EVENTS) ?? throw new \LogicException('The events role is a starting role with a key.')],
                typedParameters: [...NoticeValues::TYPED, RoleHoldersOfEntry::PERSON => 'A member'],
                namesRecord: 'instructorApplicationId',
            ),
            self::toPerson(self::ACCEPTED, HookName::InstructorApplicationAccepted, 'You can teach {course}', 'Hello {name}. Your application to teach {course} was accepted. You are one of its instructors now: {link}'),
            self::toPerson(self::DECLINED, HookName::InstructorApplicationDeclined, 'Your application to teach {course} was declined', 'Hello {name}. Your application to teach {course} was declined. {reason}'),
        ];
    }

    /**
     * One notice to the person who applied, caused by a hook, by email or a chat direct message, which
     * cannot be turned off.
     *
     * @param  string  $key  Its key.
     * @param  HookName  $hook  The hook that causes it.
     * @param  string  $subject  Its email's subject.
     * @param  string  $body  Its words.
     */
    private static function toPerson(string $key, HookName $hook, string $subject, string $body): NotificationEntry
    {
        $named = [];
        preg_match_all('/\{([a-zA-Z]+)\}/', $subject.' '.$body, $named);

        return new NotificationEntry(
            key: $key,
            hook: $hook,
            receivers: PersonOfInstructorApplication::class,
            audience: Audience::Person,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: array_intersect_key(self::SAMPLES, array_flip($named[1])),
            typedParameters: array_intersect_key(NoticeValues::TYPED, array_flip($named[1])),
        );
    }
}
