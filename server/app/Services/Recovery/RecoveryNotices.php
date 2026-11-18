<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\TextNotice;
use App\Enums\Notifications\Timing;
use App\Enums\Recovery\RecoveryCause;
use App\Enums\Recovery\RecoveryMethodRequestReason;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationSequence;
use App\Support\Notifications\SequenceStep;
use App\Support\Notifications\Wording;

/**
 * The notices and the sequences of recovery (docs/design.md PAY-21, PAY-23, PAY-24, PAY-28, PAY-29,
 * PAY-49, MSG-2, MSG-9, NTF-4, decision 34): what the part declares to the notifications part, and the
 * words a notice is filled with that depend on why a payment failed.
 *
 * A case's sequence widens as it goes: on the day it opens an email, then on day 3 and day 7 the same
 * problem again on every channel the member has, a text among them where they agreed to texts. Only the
 * payment problem may go by text (D94). Every message about a case carries the case's own link, made as
 * the message is sent, that pays what the case owes in one tap (PAY-24). The final notice before grace
 * ends goes to every person on the plan, the payer with the link and the others without; the come-back
 * after a lapse leads to the join pages, where the person starts a new term that day (PAY-29, D269); a
 * request to save a method carries a link of its own that saves one for a person who holds none, and
 * leads a person who holds one to the portal, where they sign in (D130, D227); and a person who was asked
 * is told once a method is saved (R568). Each
 * notice is about the person's own money, so none may be switched off (NTF-3), and each names the check
 * that its reason still holds, since each is sent later than what caused it. Each notice to the payer of a
 * payment that failed, the final one among them, goes on every channel the payer has, whatever they chose,
 * since missing one costs them their membership (NTF-9); the step that opens a case goes so too, though it
 * names email alone, and a text still goes only in a step that names it.
 */
final readonly class RecoveryNotices
{
    /** The first notice of a case: the payment did not go through. */
    public const string PAYMENT_FAILED = 'recovery.paymentFailed';

    /** A later step of a case: the payment is still due. The one notice of the part that may go by text. */
    public const string PAYMENT_PROBLEM = TextNotice::PaymentProblem->value;

    /** The final notice to the payer before a membership's grace ends. */
    public const string FINAL_NOTICE = 'recovery.finalNotice';

    /** The final notice to the other people on a plan before its grace ends (PAY-28). */
    public const string FINAL_NOTICE_HOUSEHOLD = 'recovery.finalNoticeHousehold';

    /** A step of the come-back after a membership lapsed (PAY-29). */
    public const string COME_BACK = 'recovery.comeBack';

    /** A step of a request to save a payment method with nothing owed (PAY-49). */
    public const string METHOD_REQUESTED = 'recovery.methodRequested';

    /** The person who was asked to save a payment method is told one is saved (R568). */
    public const string METHOD_SAVED = 'recovery.methodSaved';

    /** The sequence of a membership's dues. */
    public const string DUES = 'recovery.dues';

    /** The sequence of an extra service (PAY-30). */
    public const string ITEM = 'recovery.item';

    /** The sequence of a recurring donation. */
    public const string DONATION = 'recovery.donation';

    /** The sequence of a subscription the payment company runs itself, whose payment is late (PAY-58). */
    public const string LEGACY_SUBSCRIPTION = 'recovery.legacySubscription';

    /** The sequence of a renewal by invoice not paid by its due day, which no charge failed (PAY-22). */
    public const string INVOICE_NOT_PAID = 'recovery.invoiceNotPaid';

    /** The sequence of the come-back after a lapse (PAY-29). */
    public const string COME_BACK_SEQUENCE = 'recovery.comeBackSeries';

    /** The sequence of a request to save a method (PAY-49). */
    public const string METHOD_REQUEST = 'recovery.methodRequest';

    /** The path of the frontend's page a case's link opens, its secret in the query. */
    public const string LINK_PATH = '/pay';

    /** The name of the link's secret in that page's query. */
    public const string LINK_QUERY = 'link';

    /** The path of the portal's page where a person saves a method. */
    public const string SAVE_METHOD_PATH = '/portal/payments';

    /** The path of the frontend's page a request's link opens, its secret in the query. */
    public const string SAVE_LINK_PATH = '/saveCard';

    /** The path of the frontend's join pages, where a person whose membership ended comes back by a new term. */
    public const string COME_BACK_PATH = '/join';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = [
        'name' => 'Sample Person',
        'organization' => 'Organization name',
        'amount' => '$25.00',
        'what' => 'Monthly membership',
        'whatToDo' => 'We will try again in a few days, or you can pay now.',
        'endsOn' => 'the day access ends',
        'why' => 'The way you pay is moving to a new payment company.',
        'address' => 'the portal\'s address',
        'how' => 'You do not need to sign in. The link works for 30 days.',
        'method' => 'card ending 4242',
        'methodId' => 'Pm7mZx2NvR9tLb4WpY8sHd',
        'caseId' => 'Kq7mZx2NvR9tLb4WpY8sHd',
        'requestId' => 'Kq7mZx2NvR9tLb4WpY8sHd',
        'payLink' => 'https://frontend.example.org/pay?link=sample',
    ];

    /**
     * Every notice of the part, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::entry(self::PAYMENT_FAILED, Audience::Payer, [Channel::Email, Channel::ChatDirectMessage], RecoveryCaseStillOpen::class,
                'A payment to {organization} did not go through',
                'Hello {name}. Your payment of {amount} for {what} did not go through. {whatToDo} You can pay it here: {payLink}',
                '{organization}: your payment of {amount} for {what} did not go through. Pay it here: {payLink}', ['payLink'], everywhere: true),
            self::entry(self::PAYMENT_PROBLEM, Audience::Payer, [Channel::Email, Channel::ChatDirectMessage, Channel::Text], RecoveryCaseStillOpen::class,
                'Your payment to {organization} is still due',
                'Hello {name}. Your payment of {amount} for {what} is still due. {whatToDo} You can pay it here: {payLink}',
                '{organization}: your payment of {amount} for {what} is still due. Pay it here: {payLink}', ['payLink'], everywhere: true),
            self::entry(self::FINAL_NOTICE, Audience::Payer, [Channel::Email, Channel::ChatDirectMessage], RecoveryCaseStillOpen::class,
                'Access with {organization} ends on {endsOn}',
                'Hello {name}. Your payment of {amount} for {what} is still due, and access ends on {endsOn} unless it is paid. You can pay it here: {payLink}',
                '{organization}: your payment of {amount} for {what} is still due, and access ends on {endsOn} unless it is paid. Pay it here: {payLink}', ['payLink'], everywhere: true),
            self::entry(self::FINAL_NOTICE_HOUSEHOLD, Audience::Person, [Channel::Email, Channel::ChatDirectMessage], RecoveryCaseStillOpen::class,
                'Access with {organization} ends on {endsOn}',
                'Hello {name}. A payment for {what} is still due, and the access it gives ends on {endsOn} unless it is paid. The person who pays for it has been told how to pay.',
                '{organization}: a payment for {what} is still due, and the access it gives ends on {endsOn} unless it is paid.', []),
            self::entry(self::COME_BACK, Audience::Payer, [Channel::Email, Channel::ChatDirectMessage], RecoveryComeBackStillOpen::class,
                'Come back to {organization}',
                'Hello {name}. Your {what} has ended. You are welcome back at any time, and certifications that have not expired still count. You can come back here: {address}',
                '{organization}: your {what} has ended, and you are welcome back at any time: {address}', []),
            self::entry(self::METHOD_REQUESTED, Audience::Person, [Channel::Email, Channel::ChatDirectMessage], MethodRequestStillWaiting::class,
                'Please save a card with {organization}',
                'Hello {name}. {why} Nothing is charged now. Please save a card here: {address} {how}',
                '{organization}: {why} Nothing is charged now. Save a card here: {address}', ['address']),
            self::entry(self::METHOD_SAVED, Audience::Person, [Channel::Email, Channel::ChatDirectMessage], MethodStillSaved::class,
                'Your card is saved with {organization}',
                'Hello {name}. Thank you. A {method} is now saved with {organization}, and your renewals are charged to it. Nothing was charged now. If you did not save it, sign in and remove it here: {address}, or ask an admin.',
                '{organization}: a {method} is now saved for your renewals. Nothing was charged. Not you? {address}', []),
        ];
    }

    /**
     * Every sequence of the part, with its default steps (decision 34). The receivers of a case's
     * sequences issue the case's link as each step is sent.
     *
     * @return list<NotificationSequence>
     */
    public static function sequences(): array
    {
        $caseSteps = [
            new SequenceStep(0, self::PAYMENT_FAILED, [Channel::Email]),
            new SequenceStep(3, self::PAYMENT_PROBLEM, [Channel::Email, Channel::ChatDirectMessage, Channel::Text]),
            new SequenceStep(7, self::PAYMENT_PROBLEM, [Channel::Email, Channel::ChatDirectMessage, Channel::Text]),
        ];

        return [
            new NotificationSequence(self::DUES, RecoveryCaseReceivers::class, $caseSteps),
            new NotificationSequence(self::ITEM, RecoveryCaseReceivers::class, $caseSteps),
            new NotificationSequence(self::DONATION, RecoveryCaseReceivers::class, [
                new SequenceStep(0, self::PAYMENT_FAILED, [Channel::Email]),
                new SequenceStep(3, self::PAYMENT_PROBLEM, [Channel::Email, Channel::ChatDirectMessage]),
            ]),
            new NotificationSequence(self::LEGACY_SUBSCRIPTION, RecoveryCaseReceivers::class, $caseSteps),
            new NotificationSequence(self::INVOICE_NOT_PAID, RecoveryCaseReceivers::class, [
                new SequenceStep(0, self::PAYMENT_PROBLEM, [Channel::Email]),
                new SequenceStep(3, self::PAYMENT_PROBLEM, [Channel::Email, Channel::ChatDirectMessage, Channel::Text]),
                new SequenceStep(7, self::PAYMENT_PROBLEM, [Channel::Email, Channel::ChatDirectMessage, Channel::Text]),
            ]),
            new NotificationSequence(self::COME_BACK_SEQUENCE, RecoveryCaseReceivers::class, [
                new SequenceStep(0, self::COME_BACK, [Channel::Email]),
                new SequenceStep(14, self::COME_BACK, [Channel::Email, Channel::ChatDirectMessage]),
                new SequenceStep(45, self::COME_BACK, [Channel::Email, Channel::ChatDirectMessage]),
            ]),
            new NotificationSequence(self::METHOD_REQUEST, MethodRequestReceivers::class, [
                new SequenceStep(0, self::METHOD_REQUESTED, [Channel::Email]),
                new SequenceStep(3, self::METHOD_REQUESTED, [Channel::Email, Channel::ChatDirectMessage]),
                new SequenceStep(7, self::METHOD_REQUESTED, [Channel::Email, Channel::ChatDirectMessage]),
            ]),
        ];
    }

    /**
     * The sequence a case for a thing of one type runs: a subscription's that the payment company runs
     * itself, whatever the type, where that is why it opened (PAY-58); an unpaid invoice's, whose every step
     * says the payment is still due since no payment was tried, where that is why (PAY-22); otherwise a
     * service's, a donation's, or a membership's dues for any other type, since a renewal bills nothing else.
     *
     * @param  InvoiceLineType  $type  The type of the thing's lines.
     * @param  ?RecoveryCause  $cause  Why the case opened; null where the caller does not say.
     */
    public static function sequenceOf(InvoiceLineType $type, ?RecoveryCause $cause = null): string
    {
        if ($cause === RecoveryCause::SubscriptionNotPaid) {
            return self::LEGACY_SUBSCRIPTION;
        }
        if ($cause === RecoveryCause::InvoiceNotPaid) {
            return self::INVOICE_NOT_PAID;
        }

        return match ($type) {
            InvoiceLineType::ItemTerm => self::ITEM,
            InvoiceLineType::Donation => self::DONATION,
            default => self::DUES,
        };
    }

    /**
     * Whether a sequence is about a case and carries its link.
     *
     * @param  string  $sequenceKey  The sequence's key.
     */
    public static function carriesLink(string $sequenceKey): bool
    {
        return in_array($sequenceKey, [self::DUES, self::ITEM, self::DONATION, self::LEGACY_SUBSCRIPTION, self::INVOICE_NOT_PAID], true);
    }

    /**
     * What the member is asked to do, by why the payment failed (PAY-21, R183): a failure that may work
     * later is tried again; a method that will never work, and one the payer must act on, are not, and the
     * member is told to pay another way at once. A renewal by invoice that was not paid was never charged,
     * so its member is told that nothing is charged for it and how they may pay (PAY-22).
     *
     * @param  RecoveryCause  $cause  The cause the case opened with.
     * @param  ?PaymentFailureReason  $latest  Why the latest of its charges failed, where one did.
     */
    public static function whatToDo(RecoveryCause $cause, ?PaymentFailureReason $latest): string
    {
        $now = $latest === null ? $cause : RecoveryCause::ofFailure($latest);

        return match ($now) {
            RecoveryCause::TryAgainLater, RecoveryCause::CompanyFault => 'We will try it again in a few days, or you can pay it now.',
            RecoveryCause::NeverWorks => 'The payment method on file cannot be charged, so please pay with another one. It becomes your saved method for later payments.',
            RecoveryCause::PayerMustAct => 'Your bank or card needs you to act before it can be charged, so please pay now, with the same method once you have acted, or with another one.',
            RecoveryCause::NoSavedMethod => 'There is no payment method on file, so please pay now. The method you use becomes your saved method for later payments.',
            RecoveryCause::SubscriptionNotPaid => 'Your subscription with your payment company did not pay this time, and we cannot charge it from here. Please fix it with your payment company, or pay now. The method you use becomes your saved method for later payments.',
            RecoveryCause::InvoiceNotPaid => 'Your invoice for it has not been paid yet, and nothing is charged for it. You can pay it now, or pay an admin by cash or by check.',
        };
    }

    /**
     * Why a person is asked to save a method, in plain words.
     *
     * @param  RecoveryMethodRequestReason  $reason  The reason.
     */
    public static function why(RecoveryMethodRequestReason $reason): string
    {
        return match ($reason) {
            RecoveryMethodRequestReason::PluginClosing => 'Payments are moving to a new payment company, and the payment method you have on file stays with the old one.',
            RecoveryMethodRequestReason::CardNotTakenOver => 'We are moving to a new member system, and the card you pay your dues with cannot be moved to it. Your dues, your renewal day and your access card stay the same.',
            RecoveryMethodRequestReason::LegacySubscriber => 'You pay by a subscription the payment company runs, and you are invited to move to a saved payment method here.',
        };
    }

    /**
     * One notice, about the person's own money, that may not be switched off.
     *
     * @param  string  $key  Its key.
     * @param  Audience  $audience  Who it tells.
     * @param  list<Channel>  $channels  Its channels.
     * @param  class-string<RecoveryCaseStillOpen|RecoveryComeBackStillOpen|MethodRequestStillWaiting|MethodStillSaved>  $reason  The check that its reason still holds.
     * @param  string  $subject  Its email's subject.
     * @param  string  $long  Its long words.
     * @param  string  $short  Its short words.
     * @param  list<string>  $secrets  The parameters that are secret, as a link that saves or pays.
     * @param  bool  $everywhere  Whether it goes on every channel the person has, whatever they chose (NTF-9).
     */
    private static function entry(string $key, Audience $audience, array $channels, string $reason, string $subject, string $long, string $short, array $secrets, bool $everywhere = false): NotificationEntry
    {
        $named = [];
        preg_match_all('/\{([a-zA-Z]+)\}/', $subject.' '.$long.' '.$short, $named);
        $kept = match ($reason) {
            MethodRequestStillWaiting::class => 'requestId',
            MethodStillSaved::class => 'methodId',
            default => 'caseId',
        };
        $samples = array_intersect_key(self::SAMPLES, array_flip([...$named[1], $kept]));

        return new NotificationEntry(
            key: $key,
            hook: null,
            receivers: null,
            audience: $audience,
            channels: $channels,
            canBeTurnedOff: false,
            everywhere: $everywhere,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $long), Wording::short($short)],
            samples: $samples,
            secretParameters: $secrets,
            reason: $reason,
            typedParameters: ['name' => 'there'],
        );
    }
}
