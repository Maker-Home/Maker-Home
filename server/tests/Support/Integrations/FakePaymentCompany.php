<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\PaymentAdoptableMethod;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentOutsidePayment;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentSavedMethod;
use App\Contracts\Capabilities\PaymentSettlement;
use App\Contracts\Capabilities\PaymentSubscriptionPayment;
use App\Contracts\Capabilities\PaymentTransaction;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationType;
use App\Support\Memberships\Money;
use Tests\Support\Integrations\Conformance\PaymentInterfaceConformance;

/**
 * The payment company behind {@see FakePaymentPlugin}, in memory (docs/design.md INT-5): what it has
 * taken, given back, saved and been asked, kept apart from the plugin, which the registry makes afresh
 * for each hand-out. A test binds one in the container, so every fake plugin it is handed sees the same
 * company, and reads what the company did.
 *
 * A word chooses an outcome: `succeeded`, `pending`, or a reason of {@see PaymentFailureReason}. A payer's
 * entry gives it as `testOutcome`, and a saved method's token carries the word it was saved with, so a
 * charge to it later ends the same way; `refundOutcome` in the entry chooses how a refund of its charge,
 * or of a later charge to its method, ends.
 *
 * It signs the calls it sends unless a test says it signs nothing ({@see $signsCalls}); then it keeps
 * each call it sends ({@see send()}), so its plugin proves a call only by asking it back for the call
 * by its id.
 */
final class FakePaymentCompany
{
    /** The host its scripts load from and its fields are framed from. */
    public const string FIELDS_HOST = 'fields.fake-payments.example';

    /** The host its fields call. */
    public const string API_HOST = 'api.fake-payments.example';

    /** The host of its own page, which a payer is sent to. */
    public const string PAGE_HOST = 'pay.fake-payments.example';

    /** @var list<PaymentAbility> The abilities its plugin has; all of them unless a test says otherwise. */
    public array $declared;

    /** How its plugin shows a checkout. */
    public PaymentPresentationType $presents = PaymentPresentationType::Fields;

    /** The attribute its fields' script reads the page's nonce from; null where it needs none, as most do not. */
    public ?string $nonceAttribute = null;

    /** When every checkout it begins runs out; null where it does not say, as many companies do not. */
    public ?\DateTimeImmutable $checkoutsExpireAt = null;

    /** @var array<string, PaymentCharge> Every charge and hold it has, by the system's own reference. */
    public array $charges = [];

    /** @var array<string, string> The charges it made before the system, which carry none of the system's ids: each charge's key in {@see}, by the company's own id for it. */
    public array $madeElsewhere = [];

    /** @var array<string, string> The card's last four digits of each charge it made before the system, by the company's own id; none where it gives none. */
    public array $madeElsewhereCards = [];

    /** @var array<string, true> The charges it made before the system that it since voided, by the company's own id. */
    public array $voidedElsewhere = [];

    /** @var array<string, int> How many times it took money, or held it, under each reference. */
    public array $taken = [];

    /** @var array<string, bool> Whether its plugin was last asked to charge a saved method as recurring, under each reference. */
    public array $recurring = [];

    /** @var array<string, int> How many times it took money it held, under each reference. */
    public array $captured = [];

    /** @var array<string, PaymentRefund> Every refund it was asked for, by the system's own reference, as it now stands. */
    public array $refunds = [];

    /** @var array<string, string> The charge each refund gives back from, by the refund's reference. */
    public array $refundOf = [];

    /** @var array<string, int> How many times it gave money back, or began to, under each refund's reference. */
    public array $givenBack = [];

    /** @var array<string, string> How a refund of each charge ends, by the charge's reference: a word as {@see outcomeOf()} reads it. */
    public array $refundsEnd = [];

    /** @var array<string, PaymentSavedMethod> Every method it holds, by its token. */
    public array $methods = [];

    /** @var array<string, string> How a later charge to each method ends, by the method's token, in place of the word it was saved with: a card short of funds that works later. */
    public array $methodsNowEnd = [];

    /** @var array<string, string> How a refund of a charge to each method ends, by the method's token. */
    public array $methodRefundsEnd = [];

    /** @var array<string, PaymentCheckoutRequest> Every checkout begun, by its reference. */
    public array $checkouts = [];

    /** @var list<string> The subscriptions it runs, by its own id. */
    public array $subscriptions = ['fake-sub-running'];

    /** @var list<string> The subscriptions it was told to end, each once. */
    public array $endedSubscriptions = [];

    /** @var list<PaymentAdoptableMethod> The methods already in its account, to be adopted. */
    public array $adoptable = [];

    /** @var array<string, PaymentSavedMethod> The methods another company handed over, by their token here. */
    public array $handedOver = [];

    /** @var list<PaymentSettlement> Its payouts. */
    public array $settlements = [];

    /**
     * @var list<PaymentOutsidePayment> The payments taken at it outside this system, each as it now
     *                                  stands, with its donation and when it last changed where a test
     *                                  scripts them.
     */
    public array $outside = [];

    /**
     * @var list<PaymentTransaction> The charges and refunds it made, one by one, in its order, as it
     *                               lists them a page of the limit asked at a time.
     */
    public array $transactions = [];

    /**
     * @var list<PaymentSubscriptionPayment> The payments it took for the subscriptions it runs itself, in
     *                                       its order, as it lists them a page of the limit asked at a time.
     */
    public array $subscriptionPayments = [];

    /** @var list<PaymentPeriodRequest> Each page of subscription payments its plugin was asked for, in order. */
    public array $subscriptionPaymentsAsked = [];

    /**
     * @var array<string, string> What a call of its plugin answers wrongly, by the call's name, for a
     *                            test of the guard: `amount` (another amount), `held` (a checkout's
     *                            charge held and not taken), `method` (a method saved that nobody asked
     *                            to save), `refusal` (a refusal whose words hold a card's number, of a
     *                            charge or of processing an incoming call),
     *                            `emptyRefusal` (a refusal with no words for a developer),
     *                            `throwsWords` (a contract exception whose message holds one, of a charge or its own test) or
     *                            `swallowsDatabaseError` (it answers rightly after a statement of the
     *                            database failed under it and it kept going, as a careless plugin might),
     *                            of a read of a charge or of payouts, `unavailable` (it cannot be asked now), of payouts,
     *                            `unavailableAfterFirstPage` (it no longer takes a cursor), of
     *                            transactions (`readTransactions`), `unavailable`, `settingsNeeded` (an
     *                            admin must act), `repeatsAcrossPages` (each page after the first
     *                            begins with the last of the page before) or `includesEnd` (a period
     *                            lists what was made at its end too),
     *                            of subscription payments (`readSubscriptionPayments`), `unavailable`,
     *                            `settingsNeeded`, `onePerPage` (a page holds one payment) or `neverEnds`
     *                            (every page gives a cursor to another),
     *                            of asking back, `unnamed` (a call proven with no sender's id for it),
     *                            of a checkout completed again, `savesAgain` (a method saved anew where
     *                            the one it saved was removed), of a refund, `byCompanyIdAlone` or
     *                            `byReferenceAlone` (the charge found by one of its two ids and the
     *                            other not checked), or of keeping a call, `cardNumber` (a card's number
     *                            beside what is kept) or `methodCardholder` (a saved card's holder kept
     *                            beside its hints).
     */
    public array $answersWrong = [];

    /** @var array<string, \Closure(): void> What a test runs as the company is asked, by the plugin's call, before it answers: a look at what the system holds while it waits on the company. */
    public array $whileAsked = [];

    /** @var array<string, PaymentCheckoutOutcome> What each checkout it completed answered, by its reference, so a repeat answers it again. */
    public array $completed = [];

    /**
     * @var list<string> The calls of its plugin that are to act and then give no answer, each once:
     *                   `completeCheckout`, `chargeSavedMethod` or `refund`. The money moves, and the
     *                   plugin throws as one does that timed out reading the answer.
     */
    public array $actsWithoutAnswering = [];

    /** Whether it signs the calls it sends; one that signs nothing is asked back for each. */
    public bool $signsCalls = true;

    /** Whether the plugin over it keeps each call whole, card and all, as no plugin may: the suite fails it. */
    public bool $keepsWhole = false;

    /** @var array<string, string> The calls it sent, by their id: each body as it sent it. */
    public array $sentCalls = [];

    /** The host its plugin asks it at about a call, as its settings would fix it. */
    public const string HOST = 'company.example.test';

    /** @var list<string> The host of each request its plugin made of it to ask about a call, in order. */
    public array $askedOf = [];

    /** How the next asking back of it fails: true out of reach, false answering 503; null for not at all. */
    public ?bool $senderFails = null;

    /**
     * @param  ?list<PaymentAbility>  $declared  The abilities its plugin has; null for all.
     */
    public function __construct(?array $declared = null)
    {
        $this->declared = $declared ?? PaymentAbility::cases();
    }

    /**
     * Whether its plugin has an ability.
     *
     * @param  PaymentAbility  $ability  The ability.
     */
    public function has(PaymentAbility $ability): bool
    {
        return in_array($ability, $this->declared, true);
    }

    /**
     * The outcome a word chooses; null for a word that chooses none.
     *
     * @param  string  $word  The word.
     * @return ?array{0: PaymentOutcome, 1: ?PaymentFailureReason}
     */
    public static function outcomeOf(string $word): ?array
    {
        if ($word === PaymentOutcome::Succeeded->value || $word === PaymentOutcome::Pending->value) {
            return [PaymentOutcome::from($word), null];
        }
        $reason = PaymentFailureReason::tryFrom($word);

        return $reason === null ? null : [PaymentOutcome::Failed, $reason];
    }

    /**
     * The word that chooses an outcome.
     *
     * @param  PaymentOutcome  $outcome  The outcome.
     * @param  ?PaymentFailureReason  $reason  Its reason, when it fails.
     */
    public static function wordFor(PaymentOutcome $outcome, ?PaymentFailureReason $reason = null): string
    {
        return $reason->value ?? $outcome->value;
    }

    /**
     * Send a call, keeping it as it was sent, under its id.
     *
     * @param  string  $callId  The call's own id.
     * @param  string  $body  Its body.
     */
    public function send(string $callId, string $body): void
    {
        $this->sentCalls[$callId] = $body;
    }

    /**
     * Settle a refund that is pending, as the company does later by itself.
     *
     * @param  string  $reference  The refund's reference.
     * @param  \DateTimeImmutable  $at  When.
     */
    public function settleRefund(string $reference, \DateTimeImmutable $at): void
    {
        $pending = $this->refunds[$reference] ?? null;
        if ($pending !== null && $pending->outcome === PaymentOutcome::Pending) {
            $this->refunds[$reference] = new PaymentRefund($reference, $pending->companyReference ?? 'fake-re-'.$reference, PaymentOutcome::Succeeded, null, $pending->amount, $at);
        }
    }

    /**
     * What is left of a charge to give back: what it took, less every refund of it that did not fail.
     *
     * @param  string  $chargeReference  The charge's reference.
     */
    public function leftOf(string $chargeReference): int
    {
        $left = ($this->charges[$chargeReference] ?? null)?->amount->amount ?? 0;
        foreach ($this->refundOf as $refund => $charge) {
            if ($charge === $chargeReference && isset($this->refunds[$refund]) && $this->refunds[$refund]->outcome !== PaymentOutcome::Failed) {
                $left -= $this->refunds[$refund]->amount->amount;
            }
        }

        return $left;
    }

    /**
     * The charge or hold it gave an id, whatever reference it is under; null for an id it never gave.
     *
     * @param  string  $companyReference  Its own id for the charge.
     */
    public function chargeByCompanyReference(string $companyReference): ?PaymentCharge
    {
        foreach ($this->charges as $charge) {
            if ($charge->companyReference === $companyReference) {
                return $charge;
            }
        }

        return null;
    }

    /**
     * A charge the company made before the system, as another system had it made: taken whole, known to
     * the system by the company's own id alone. Answers that id.
     *
     * @param  int  $amount  What it took, in minor units.
     * @param  string  $currency  Its currency.
     * @param  \DateTimeImmutable  $at  When it was taken.
     * @param  ?string  $cardLastFour  The card's last four digits it gives; null for none.
     * @param  bool  $taken  Whether it took the money; false for a charge that failed.
     */
    public function chargedElsewhere(int $amount, string $currency, \DateTimeImmutable $at, ?string $cardLastFour = null, bool $taken = true): string
    {
        // In letters alone, so no run of it reads as a card's number and has the reference refused.
        $companyReference = 'fake-elsewhere-'.PaymentInterfaceConformance::randomPart(random_bytes(8));
        $key = 'elsewhere:'.$companyReference;
        $this->charges[$key] = $taken
            ? new PaymentCharge($key, $companyReference, PaymentOutcome::Succeeded, null, new Money($amount, $currency), $at)
            : new PaymentCharge($key, $companyReference, PaymentOutcome::Failed, PaymentFailureReason::NeverWorks, new Money($amount, $currency), $at);
        $this->madeElsewhere[$companyReference] = $key;
        if ($cardLastFour !== null) {
            $this->madeElsewhereCards[$companyReference] = $cardLastFour;
        }

        return $companyReference;
    }

    /**
     * Settle a charge that is pending, as the company does later by itself.
     *
     * @param  string  $reference  The charge's reference.
     * @param  \DateTimeImmutable  $at  When.
     */
    public function settle(string $reference, \DateTimeImmutable $at): void
    {
        $pending = $this->charges[$reference] ?? null;
        if ($pending !== null && $pending->outcome === PaymentOutcome::Pending) {
            $this->charges[$reference] = new PaymentCharge($reference, $pending->companyReference ?? 'fake-ch-'.$reference, PaymentOutcome::Succeeded, null, $pending->amount, $at);
        }
    }
}
