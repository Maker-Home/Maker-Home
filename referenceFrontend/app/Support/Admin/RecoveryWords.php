<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Channel;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\MessageState;
use App\ApiClient\RecoveryCaseNextStep;
use App\ApiClient\RecoveryCaseStanding;
use App\ApiClient\RecoveryNextStepType;

/**
 * The words of the payments board and of a recovery case's page (docs/design.md PAY-26, PAY-35, ADM-12):
 * the board's status filter, the types a case is for, the days a case is overdue from the day its first
 * line was due, the next step with its day, and a message sent to the payer, by its notification, its
 * channel and its status. A value a newer server sends that this frontend does not know is read as its
 * key in words ({@see Words::of()}).
 */
final class RecoveryWords
{
    /** The status filter's value for every open case, the board's default. */
    public const string OPEN = 'open';

    /** The types a case can be for: a membership or a service (PAY-35). */
    public const array TYPES = [InvoiceLineType::MembershipTerm, InvoiceLineType::ServiceTerm];

    /**
     * The status filter's choices, each value with its words, in the order the chips draw them.
     *
     * @return array<string, string>
     */
    public static function statusChoices(): array
    {
        $choices = [self::OPEN => 'Open'];
        foreach ([RecoveryCaseStanding::WithAdmins, RecoveryCaseStanding::WaitingOnMember, RecoveryCaseStanding::Retrying, RecoveryCaseStanding::Recovered, RecoveryCaseStanding::Ended] as $standing) {
            $choices[$standing->value] = BillingWords::caseStanding($standing);
        }

        return $choices;
    }

    /**
     * The standings the API is asked for under one value of the status filter, with a comma between.
     *
     * @param  string  $status  A key of {@see statusChoices()}.
     */
    public static function standingsFor(string $status): string
    {
        return $status === self::OPEN
            ? implode(',', [RecoveryCaseStanding::Retrying->value, RecoveryCaseStanding::WaitingOnMember->value, RecoveryCaseStanding::WithAdmins->value])
            : $status;
    }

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
}
