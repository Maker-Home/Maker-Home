<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Channel;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\MembershipGraceExtension;
use App\ApiClient\MessageState;
use App\ApiClient\RecoveryCaseNextStep;
use App\ApiClient\RecoveryNextStepType;

/**
 * The words of the payments board and of a recovery case's page (docs/design.md PAY-26, PAY-35, ADM-12):
 * the types a case is for, the days a case is overdue from the day its first line was due, the next step
 * with its day, an admin's extension of a membership's grace, and a message sent to the payer, by its notification, its channel and its status. A value a newer server sends that this frontend does not know is read as its
 * key in words ({@see Words::of()}).
 */
final class RecoveryWords
{
    /** The types a case can be for: a membership or a service (PAY-35). */
    public const array TYPES = [InvoiceLineType::MembershipTerm, InvoiceLineType::ItemTerm];

    /** Why Extend grace cannot be pressed for a membership not past its last paid day, as the API refuses it. */
    public const string NOT_IN_GRACE = 'You can extend grace only while a membership is in grace.';

    /**
     * The whole days from the day a case's first line was due to today, never below nothing.
     *
     * @param  string  $dueOn  The due day, `Y-m-d`.
     * @param  string  $today  Today in the organization's time zone, `Y-m-d`.
     */
    public static function daysOverdue(string $dueOn, string $today): int
    {
        $due = \DateTimeImmutable::createFromFormat('!Y-m-d', $dueOn);
        $now = \DateTimeImmutable::createFromFormat('!Y-m-d', $today);
        if ($due === false || $now === false || $now <= $due) {
            return 0;
        }

        return (int) $due->diff($now)->days;
    }

    /**
     * The next step of an open case with its day: "Retry, 18 Jan 2030", "Contact the payer, 22 Jan
     * 2030"; "None" where nothing comes.
     *
     * @param  ?RecoveryCaseNextStep  $step  The step as the API gives it; null for none.
     */
    public static function nextStep(?RecoveryCaseNextStep $step): string
    {
        if ($step === null) {
            return 'None';
        }
        $words = match ($step->type) {
            RecoveryNextStepType::ExpectedPayment => 'Payment expected',
            RecoveryNextStepType::Retry => 'Retry',
            RecoveryNextStepType::Message => 'Next message',
            RecoveryNextStepType::Contact => 'Contact the payer',
            default => Words::of($step->type),
        };

        return $words.', '.MembershipWords::day($step->on);
    }

    /**
     * A message's notification, by its key's dotted parts in words; a dash where it has none.
     *
     * @param  ?string  $notificationKey  The notification's key.
     */
    public static function notification(?string $notificationKey): string
    {
        return $notificationKey === null ? '—' : Words::of(str_replace(['.', '_'], ' ', $notificationKey));
    }

    /**
     * The channel a message went on.
     *
     * @param  Channel|string  $channel  The channel.
     */
    public static function channel(Channel|string $channel): string
    {
        return match ($channel) {
            Channel::Email => 'Email',
            Channel::ChatDirectMessage => 'Direct message in chat',
            Channel::ChatChannel => 'Chat channel',
            Channel::Text => 'Text message',
            default => Words::of($channel),
        };
    }

    /**
     * Where a message stands.
     *
     * @param  MessageState|string  $state  The status.
     */
    public static function messageState(MessageState|string $state): string
    {
        return match ($state) {
            MessageState::Waiting => 'Waiting to send',
            MessageState::Sent => 'Sent',
            MessageState::Delivered => 'Delivered',
            MessageState::Bounced => 'Bounced',
            MessageState::Complained => 'Marked as spam',
            MessageState::Failed => 'Not sent',
            default => Words::of($state),
        };
    }

    /**
     * An admin's extension of a membership's grace: "Extended to 20 Feb 2030 by Sample Treasurer: Lost
     * their job.", the name left out where the answer gives none, and a full stop added where the reason
     * ends without one.
     *
     * @param  MembershipGraceExtension  $extension  The extension as the API gives it.
     */
    public static function graceExtended(MembershipGraceExtension $extension): string
    {
        $by = $extension->extendedBy !== null ? ' by '.$extension->extendedBy->name : '';
        $reason = trim($extension->reason);
        $end = preg_match('/[.!?]$/', $reason) === 1 ? '' : '.';

        return 'Extended to '.MembershipWords::day($extension->until).$by.': '.$reason.$end;
    }
}
