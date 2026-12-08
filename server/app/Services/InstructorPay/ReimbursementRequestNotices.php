<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\Receivers\RoleHoldersOfEntry;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;
use App\Support\Permissions\StartingRoles;

/**
 * The notices of reimbursement requests (docs/design.md INS-9 to INS-11, NTF-1, NTF-3): the treasurer's role,
 * which works the list of instructor pay, is told of each new request, which it can turn off; the instructor is
 * told when theirs is approved, with the link to Your pay, declined, with the reason, or voided, with the
 * reason, each about their own money, so none of the three can be turned off; a person finds them among the notices
 * of classes and events, beside their teaching. Nothing is told on a withdraw,
 * and the instructor is told nothing on asking. None carries a secret.
 */
final readonly class ReimbursementRequestNotices
{
    /** An instructor asked for a reimbursement, told to the treasurer's role. */
    public const string CREATED = 'reimbursementRequest.created';

    /** A request was approved, told to its instructor. */
    public const string APPROVED = 'reimbursementRequest.approved';

    /** A request was declined, told to its instructor. */
    public const string DECLINED = 'reimbursementRequest.declined';

    /** A request's approval was voided, told to its instructor. */
    public const string VOIDED = 'reimbursementRequest.voided';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = [
        ...NoticeValues::SAMPLES,
        PersonOfReimbursementRequest::AMOUNT => '$42.50',
        PersonOfReimbursementRequest::COURSE => 'Sample class',
        PersonOfReimbursementRequest::LINK => 'https://members.example.org/portal/teaching/pay',
        PersonOfReimbursementRequest::REASON => 'The receipt is for two classes; half is paid back here.',
    ];

    /**
     * The four, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     *
     * @throws \LogicException When the role that works the list of instructor pay is no starting role with a key.
     */
    public static function entries(): array
    {
        return [
            new NotificationEntry(
                key: self::CREATED,
                hook: HookName::ReimbursementRequestCreated,
                receivers: RoleHoldersOfEntry::class,
                audience: Audience::Role,
                channels: [Channel::Email, Channel::ChatDirectMessage],
                canBeTurnedOff: true,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [
                    Wording::long('{person} asked for a reimbursement', 'Hello {name}. {person} asked for a reimbursement for supplies for a class at {organization}. Find it under instructor pay: {record}'),
                    Wording::short('{person} asked for a reimbursement. Find it under instructor pay: {record}'),
                ],
                samples: [...NoticeValues::SAMPLES, RoleHoldersOfEntry::PERSON => 'Another Person', RoleHoldersOfEntry::RECORD => 'Sample class (h4Tq9ZsLw2RxK7nVb5McJp)'],
                startingRoleKeys: [StartingRoles::keyOf(TaskListKey::InstructorPay->startingRole()) ?? throw new \LogicException('The role that works the list of instructor pay is a starting role with a key.')],
                namesRecord: 'reimbursementRequestId',
            ),
            self::toPerson(self::APPROVED, HookName::ReimbursementRequestApproved, 'Your reimbursement for {course} was approved', 'Hello {name}. {amount} for {course} will be paid back with your pay: {link}'),
            self::toPerson(self::DECLINED, HookName::ReimbursementRequestDeclined, 'Your reimbursement for {course} was declined', 'Hello {name}. Your request to be paid back for {course} was declined. {reason}'),
            self::toPerson(self::VOIDED, HookName::ReimbursementRequestVoided, 'Your reimbursement for {course} was voided', 'Hello {name}. The reimbursement approved for {course} was voided, so it will not be paid. {reason}'),
        ];
    }

    /**
     * One notice to the instructor who asked, caused by a hook, by email or a chat direct message, which cannot
     * be turned off.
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
            receivers: PersonOfReimbursementRequest::class,
            audience: Audience::Person,
            group: NotificationGroup::ClassesAndEvents,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: array_intersect_key(self::SAMPLES, array_flip($named[1])),
        );
    }
}
