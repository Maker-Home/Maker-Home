<?php

declare(strict_types=1);

namespace App\Services\Reimbursements;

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
 * The notices of reimbursement requests (docs/design.md PAY-74 to PAY-77, NTF-1, NTF-3): the treasurer's role,
 * which works the list Reimbursements, is told of each new request, which it can turn off; the person who asked
 * is told when theirs is approved, with the amount and the way, declined, with the reason, or voided, with the
 * reason, each about their own money, so none of the three can be turned off; a person finds them among the
 * notices of billing and their account. Nothing is told on a withdraw, and the person is told nothing on asking.
 * None carries a secret.
 */
final readonly class ReimbursementRequestNotices
{
    /** A person asked for a reimbursement, told to the treasurer's role. */
    public const string CREATED = 'reimbursementRequest.created';

    /** A request was approved, told to its person. */
    public const string APPROVED = 'reimbursementRequest.approved';

    /** A request was declined, told to its person. */
    public const string DECLINED = 'reimbursementRequest.declined';

    /** A request's approval was voided, told to its person. */
    public const string VOIDED = 'reimbursementRequest.voided';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = [
        ...NoticeValues::SAMPLES,
        PersonOfReimbursementRequest::AMOUNT => '$42.50',
        PersonOfReimbursementRequest::WHAT => 'Plywood and wood glue',
        PersonOfReimbursementRequest::WAY => 'It will be paid to you by check, cash or transfer.',
        PersonOfReimbursementRequest::LINK => 'https://members.example.org/portal/payments',
        PersonOfReimbursementRequest::REASON => 'The receipt is for two classes; half is paid back here.',
    ];

    /**
     * The four, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     *
     * @throws \LogicException When the role that works the list Reimbursements is no starting role with a key.
     */
    public static function entries(): array
    {
        return [
            new NotificationEntry(
                key: self::CREATED,
                hook: HookName::ReimbursementRequestCreated,
                receivers: RoleHoldersOfEntry::class,
                audience: Audience::Role,
                group: NotificationGroup::BillingAndAccount,
                channels: [Channel::Email, Channel::ChatDirectMessage],
                canBeTurnedOff: true,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [
                    Wording::long('{person} asked for a reimbursement', 'Hello {name}. {person} asked to be paid back for something bought for {organization}. Find it under Reimbursements: {record}'),
                    Wording::short('{person} asked for a reimbursement. Find it under Reimbursements: {record}'),
                ],
                samples: [...NoticeValues::SAMPLES, RoleHoldersOfEntry::PERSON => 'Another Person', RoleHoldersOfEntry::RECORD => 'Plywood and wood glue (h4Tq9ZsL)'],
                startingRoleKeys: [StartingRoles::keyOf(TaskListKey::Reimbursements->startingRole()) ?? throw new \LogicException('The role that works the list Reimbursements is a starting role with a key.')],
                namesRecord: 'reimbursementRequestId',
            ),
            self::toPerson(self::APPROVED, HookName::ReimbursementRequestApproved, 'Your reimbursement for {what} was approved', 'Hello {name}. {amount} for {what} was approved. {way} {link}'),
            self::toPerson(self::DECLINED, HookName::ReimbursementRequestDeclined, 'Your reimbursement for {what} was declined', 'Hello {name}. Your request to be paid back for {what} was declined. {reason}'),
            self::toPerson(self::VOIDED, HookName::ReimbursementRequestVoided, 'Your reimbursement for {what} was voided', 'Hello {name}. The reimbursement approved for {what} was voided, so it will not be paid back. {reason}'),
        ];
    }

    /**
     * One notice to the person who asked, caused by a hook, by email or a chat direct message, which cannot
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
            group: NotificationGroup::BillingAndAccount,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: array_intersect_key(self::SAMPLES, array_flip($named[1])),
        );
    }
}
