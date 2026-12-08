<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Services\Notifications\NoticeValues;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;

/**
 * The notice to the person whose payment is disputed (docs/design.md PAY-11, NTF-3, NTF-9, MSG-2): sent once,
 * when the dispute is first recorded and announced as `payment.disputed`, it says which payment, by its amount
 * and its day, was disputed with their bank or card company, and how to reach the organization about it. It
 * says nothing of what follows. It is about the person's own money, so it may not be switched off, and it
 * goes on every channel the person has, whatever they chose, since missing it can cost them their membership.
 */
final readonly class DisputeNotices
{
    /** A payment of the person's was disputed. */
    public const string PAYMENT_DISPUTED = 'payment.disputed';

    /** The made-up values a preview and a test send are filled with. */
    public const array SAMPLES = [
        ...NoticeValues::SAMPLES,
        PayerOfDisputeHook::AMOUNT => '$25.00',
        PayerOfDisputeHook::PAID_ON => 'the day it was paid',
    ];

    /**
     * The notice, as the catalogue of notifications holds it.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $body = 'Hello {name}. Your payment of {amount} to {organization} on {paidOn} was disputed with your bank or card company. If you have a question about it, please contact an admin of {organization}.';

        return [
            new NotificationEntry(
                key: self::PAYMENT_DISPUTED,
                hook: HookName::PaymentDisputed,
                receivers: PayerOfDisputeHook::class,
                audience: Audience::Payer,
                group: NotificationGroup::BillingAndAccount,
                channels: [Channel::Email, Channel::ChatDirectMessage],
                canBeTurnedOff: false,
                everywhere: true,
                timing: Timing::AtOnce,
                defaults: [Wording::long('A payment of yours to {organization} was disputed', $body), Wording::short($body)],
                samples: self::SAMPLES,
            ),
        ];
    }
}
