<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentOutcomeUnknown;
use App\Contracts\Capabilities\PaymentSavedMethod;
use App\Contracts\HookAnnouncer;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Checkouts\CheckoutMethodSaving;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PluginWork;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Payments\PaymentsDropReason;
use App\Jobs\Payments\CarryOutCharge;
use App\Jobs\Payments\TellChargeFollowUp;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
use App\Models\People\Person;
use App\Services\Billing\EndedTerms;
use App\Services\Checkouts\CheckoutEntries;
use App\Services\Integrations\GuardedPaymentPlugin;
use App\Services\Integrations\PluginRegistry;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\PaymentReports\AutomaticRefunds;
use App\Services\Purchases\PurchasePlacing;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\PaidLineHandlerFailed;
use App\Support\Ledger\PayerNoLongerStands;
use App\Support\Memberships\Money;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Payments\PaymentsQueue;
use App\Support\Payments\PaymentsSettings;
use App\Support\Purchases\PlacingFailed;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Carries a charge out (docs/design.md PAY-16, section 8.2; decision 19 of the plan): the worker's half of
 * what {@see Charger} ordered, and the one place a charge's outcome is recorded. It holds the charge's
 * named lock for the whole of its work, so the job, a repeat of it, the settling job and an admin settling
 * it by hand never work one charge at once.
 *
 * An order is dropped unsent where it was made with the payer there and its life has passed. Otherwise it
 * is read again in the short transaction that commits `sending`, under the payer's lock: an order whose
 * method has ended since, an invoice of which passed to another payer since (MEM-2), a line of which
 * owes less than the charge's part of it, a line now billed elsewhere, or a line of a term whose membership or service has ended since is dropped unsent and its
 * follow-up told, so nothing is sent that the order would no longer make. The plugin is called outside
 * any transaction, under the charge's own id as its reference and an idempotency key made from it, and
 * the answer is recorded in a second transaction. An answer the guard kept after its time limit is an
 * answer like any other. An outcome that is not known leaves the charge
 * in `sending`, and once the setting's time has passed since it was sent it is settled through the guarded
 * plugin's {@see GuardedPaymentPlugin::settleCharge()}, which reads the charge at the payment company by
 * the system's own id: a charge found is recorded as it stands; none found means none was made, and the
 * same charge is read again as an order is and sent again under the same key, unless it was made with the
 * payer there and its life has passed, when it is dropped; a read that fails or is refused leaves it as it
 * was. A charge in `sending` is never recorded as failed by a read, and never charged under a new key.
 *
 * A refusal of a charge says nothing was done. `unavailable` puts the order back as ordered and pushes it
 * again a little later, a few times with a growing wait; an order made with the payer there then fails, to
 * be tried again later, so its lines can be paid at once; any other waits for the settling job, and fails
 * the same way once the setting's time since it was ordered has passed. Any other refusal is a charge that
 * can never be made, recorded as failed with the reason that it never works.
 *
 * A charge that succeeded is recorded on the ledger as a payment of its lines under the charge's id, on
 * the day the payment company took it, so the same charge recorded twice is one payment. Each line is paid
 * up to its part of the charge, and what a line no longer owes of its part is kept as a credit awaiting the
 * treasurer's decision, with its reason (PAY-24); a charge whose purchase could not be placed is kept whole
 * that way, with the purchase's reason ({@see Ledger::recordAwaitingDecision()}). A purchase placed in the
 * transaction whose paid line's handler throws is a placing that failed: the transaction is rolled back and
 * tried again, and after the last try it is recorded once more with nothing placed, so what was bought is
 * never both given and refunded. What a payment could
 * not apply is then refunded at once to the method that paid, in the same transaction
 * ({@see AutomaticRefunds}). Where its payer was merged into another person, it is recorded for the person kept. A charge that failed announces `payment.failed`. Its origin's follow-up is
 * told in the same transaction ({@see ChargeFollowUps}); of a charge that succeeded, under a savepoint, so
 * a follow-up that throws never undoes a payment received (decision 11).
 *
 * A charge left in `sending` or `pending` past the setting's age since it was first sent is stuck: the settling
 * job reports it at error on each run, and an admin settles it by hand ({@see settleByHand()}) from what
 * the payment company's own records show.
 *
 * A charge ordered with what a payer's entry gave at a checkout names no saved method: it is sent by
 * completing its checkout at the checkout's plugin, with the entry kept for it ({@see CheckoutEntries}),
 * under the same reference and a key made from it, and settled by reading it with that completion, so a
 * completion asked twice charges once. Its plugin is asked as for new work. Where the checkout saves the
 * method entered, a charge that succeeded saves it as the payer's saved method, or in place of the saved
 * one, in the transaction that records the payment; a method the plugin saved and that cannot be saved
 * here is said at warning, and never undoes the payment. The entry is cleared in the transaction that
 * settles the charge, whatever its outcome.
 */
final readonly class ChargeWorker
{
    /** How long the worker waits for another holder of a charge's lock, in seconds. */
    private const float LOCK_WAIT_SECONDS = 5.0;

    /** How long a write waits for the payer's lock, in seconds. */
    private const float PAYER_LOCK_WAIT_SECONDS = 10.0;

    /** How many times in a row an order the company cannot take now is pushed again soon. */
    public const int QUICK_TRIES = 3;

    /** The wait before the first quick try, in seconds; each try after waits twice the one before. */
    public const int QUICK_TRY_SECONDS = 15;

    /** The detail of a charge an admin settled by hand. */
    public const string BY_HAND_DETAIL = 'settledByHand';

    /** @var list<PaymentsChargeOrigin> The origins whose charges are one of a series on a fixed interval, sent as recurring. */
    private const array RECURRING_ORIGINS = [PaymentsChargeOrigin::Renewal, PaymentsChargeOrigin::RecoveryRetry];

    /**
     * @param  ConnectionResolverInterface  $connections  The two short transactions. Its default connection is asked at each call.
     * @param  NamedLock  $locks  Each charge's lock.
     * @param  PluginRegistry  $registry  Hands out the plugin, guarded.
     * @param  PaymentMethods  $methods  The tokens.
     * @param  Charger  $charger  Whether a line is billed elsewhere, asked again before a send.
     * @param  EndedTerms  $endedTerms  Whether what a line's term is for has ended, asked again before a send.
     * @param  Ledger  $ledger  Records a charge that succeeded.
     * @param  LedgerReader  $reader  What each line still owes.
     * @param  HookAnnouncer  $hooks  Announces a failed charge.
     * @param  ChargeFollowUps  $followUps  Told each outcome.
     * @param  CheckoutEntries  $entries  The entry a charge with a payer's entry is completed with, and what its checkout saves.
     * @param  Dispatcher  $jobs  Pushes an order put back.
     * @param  PaymentsQueue  $queue  The queue it goes on.
     * @param  SettingsReader  $settings  The life of an order made with the payer there, and the other times.
     * @param  MembershipDays  $days  The day a payment is received on.
     * @param  PurchasePlacing  $placing  Places the purchase a charge that succeeded pays, before its payment is recorded.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     * @param  StuckAge  $stuck  Whether a charge is stuck.
     * @param  AutomaticRefunds  $refunds  Orders at once the refund of what a payment could not apply.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private PluginRegistry $registry,
        private PaymentMethods $methods,
        private Charger $charger,
        private EndedTerms $endedTerms,
        private Ledger $ledger,
        private LedgerReader $reader,
        private HookAnnouncer $hooks,
        private ChargeFollowUps $followUps,
        private CheckoutEntries $entries,
        private Dispatcher $jobs,
        private PaymentsQueue $queue,
        private SettingsReader $settings,
        private MembershipDays $days,
        private PurchasePlacing $placing,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private StuckAge $stuck,
        private AutomaticRefunds $refunds,
    ) {}

    /**
     * The name of a charge's lock, which the worker, the settling job and a plugin's reports take before
     * they settle it.
     *
     * @param  string  $chargeId  The charge's public id.
     */
    public static function lockOf(string $chargeId): string
    {
        return 'payments.charge.'.$chargeId;
    }

    /**
     * Work one charge as far as it goes now: send an order, settle one sent or pending, leave one settled.
     * A charge sent more recently than the setting is left to the call that sent it, which may still be at
     * the payment company. Called outside any transaction.
     *
     * @param  string  $chargeId  The charge's public id.
     * @param  int  $putBacks  How many times in a row it was put back as ordered and pushed again soon.
     *
     * @throws \LogicException Inside a transaction, which would hold a plugin's call.
     */
    public function carryOut(string $chargeId, int $putBacks = 0): void
    {
        if ($this->connections->connection()->transactionLevel() > 0) {
            throw new \LogicException('A charge is carried out outside any transaction.');
        }
        $lock = self::lockOf($chargeId);
        if (! $this->locks->takeForSession($lock, self::LOCK_WAIT_SECONDS)) {
            $this->log->info('A charge is being worked elsewhere', ['chargeId' => $chargeId]);

            return;
        }
        try {
            $charge = Charge::query()->where('public_id', $chargeId)->first();
            if ($charge === null) {
                return;
            }
            if ($charge->state === PaymentsChargeState::Sending && ! $this->sentLongAgo($charge)) {
                $this->log->info('A charge sent only now is left to the call that sent it', ['chargeId' => $chargeId]);

                return;
            }
            match ($charge->state) {
                PaymentsChargeState::Ordered => $this->send($charge, $putBacks),
                PaymentsChargeState::Sending => $this->settle($charge, true),
                PaymentsChargeState::Pending => $this->settle($charge, false),
                PaymentsChargeState::Succeeded, PaymentsChargeState::Failed, PaymentsChargeState::Dropped => null,
            };
        } finally {
            $this->locks->releaseSession($lock);
        }
    }

    /**
     * Whether a charge is stuck: sent or pending, and first sent longer ago than the setting, so an admin
     * is alerted and may settle it by hand. Sending it again never makes it younger (PAY-16).
     *
     * @param  Charge  $charge  The charge.
     */
    public function isStuck(Charge $charge): bool
    {
        return $this->stuck->charge($charge);
    }

    /**
     * Take the lock the worker works a charge under, for the open transaction, as settling it by hand takes it
     * first: what the check of that write's `If-Match` takes first too (docs/design.md API-26).
     *
     * @param  Charge  $charge  The charge.
     * @return bool Whether it was taken; false while the worker holds it past the wait.
     */
    public function lockToSettle(Charge $charge): bool
    {
        return $this->locks->takeForTransaction(self::lockOf($charge->public_id), self::LOCK_WAIT_SECONDS);
    }

    /**
     * Take every lock settling a charge by hand takes, in its order, for the open transaction: the lock the
     * worker works it under, then for one taken the locks of placing what it pays for and its payer's, or for
     * one not taken its payers' locks, then the charge's own row. The check of that write's `If-Match` takes
     * them too, so that nothing written between the check and the write, a payment company's report of the
     * charge among them, changes what the admin settles (docs/design.md API-26, PAY-16). Taken again in the
     * same transaction, each is taken at no cost.
     *
     * @param  Charge  $charge  The charge.
     * @param  bool  $taken  Whether the admin states the company took it.
     * @return ?Charge The charge read afresh under its row's lock; null while the worker holds its lock past the
     *                 wait, and nothing else is taken.
     */
    public function lockToSettleByHand(Charge $charge, bool $taken): ?Charge
    {
        if (! $this->lockToSettle($charge)) {
            return null;
        }
        if ($taken) {
            $this->placing->lockForCharge($charge);
            $this->lockPayerRows($charge);
        } else {
            $this->lockPayer($charge);
        }

        return $this->fresh($charge);
    }

    /**
     * Settle a stuck charge by hand, as an admin states the payment company's own records show it
     * (PAY-16): taken, with the company's reference for it and the day, is recorded exactly
     * as the worker records a charge that succeeded; not taken is recorded as failed, which frees its
     * lines. A charge settled already that a report of the company contradicts is settled the same way:
     * taken, for one that failed or was dropped, records its payment as the worker would; not taken, for
     * one that succeeded, records the whole payment as given back ({@see Ledger::refundAsMade()}); and
     * what the report said is cleared. Called in the operation's transaction, under the acting admin.
     *
     * @param  Charge  $charge  The charge.
     * @param  ?string  $companyReference  The company's own id for the charge it took; null for one not taken.
     * @param  ?string  $takenOn  The day the company took it, `Y-m-d` in the organization's time zone; null for one not taken.
     * @return Charge|Refusal The charge as it now stands. A refusal with code `chargeNotStuck` for a charge
     *                        that is not sent or pending past the setting's age and that no report
     *                        contradicts, or that the worker is working now; `notFound` for a payer
     *                        merged away while it was on its way.
     *
     * @throws \LogicException Outside a transaction, or for a reference given without its day.
     */
    public function settleByHand(Charge $charge, ?string $companyReference, ?string $takenOn): Charge|Refusal
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A charge is settled by hand inside the operation\'s transaction.');
        }
        if (($companyReference === null) !== ($takenOn === null)) {
            throw new \LogicException('A charge taken is settled with its company\'s reference and its day, and one not taken with neither.');
        }
        $notStuck = new Refusal(RefusalCode::ChargeNotStuck, 'This charge is still being settled, and is not settled manually.', 'Only a charge sent or pending for longer than '.PaymentsSettings::STUCK_AFTER_SECONDS.' is settled by hand, and not while the worker holds it (PAY-16).');
        $fresh = $this->lockToSettleByHand($charge, $companyReference !== null);
        if ($fresh === null) {
            return $notStuck;
        }
        if ($fresh->reported_outcome !== null && $fresh->state->isSettled()) {
            return $this->settleContradicted($fresh, $companyReference, $takenOn);
        }
        if (! $this->isStuck($fresh)) {
            return $notStuck;
        }
        if ($companyReference !== null && $takenOn !== null) {
            // One try, the last: a purchase that cannot be placed now ends unfulfilled, its money refunded.
            $this->succeededByHand($fresh, new PaymentCharge($fresh->public_id, $companyReference, PaymentOutcome::Succeeded, null, new Money($fresh->amount, $fresh->currency), $this->days->momentOf($takenOn), detail: self::BY_HAND_DETAIL));
        } else {
            $this->failed($fresh, PaymentFailureReason::CompanyFault, self::BY_HAND_DETAIL);
        }

        return $this->fresh($fresh);
    }

    /**
     * Settle by hand a settled charge that a report contradicts, as {@see settleByHand()} says, and clear
     * what the report said. A word that agrees with how it was settled changes nothing else.
     *
     * @param  Charge  $charge  The charge, locked and read afresh.
     * @param  ?string  $companyReference  The company's own id for the charge it took; null for one not taken.
     * @param  ?string  $takenOn  The day the company took it; null for one not taken.
     * @return Charge|Refusal The charge as it now stands, or `notFound` for a payer merged away.
     */
    private function settleContradicted(Charge $charge, ?string $companyReference, ?string $takenOn): Charge|Refusal
    {
        $taken = $companyReference !== null && $takenOn !== null;
        if ($taken && $charge->state !== PaymentsChargeState::Succeeded) {
            $this->succeededByHand($charge, new PaymentCharge($charge->public_id, $companyReference, PaymentOutcome::Succeeded, null, new Money($charge->amount, $charge->currency), $this->days->momentOf($takenOn), detail: self::BY_HAND_DETAIL));
            $charge = $this->fresh($charge);
        } elseif (! $taken && $charge->state === PaymentsChargeState::Succeeded) {
            $payment = $this->reader->paymentByReference($charge->public_id);
            if ($payment !== null) {
                $given = $this->ledger->refundAsMade($payment, 'notTaken:'.$charge->public_id, 'The payment company did not take this payment after all.', $payment->amount, by: ActedBy::system());
                if ($given instanceof Refusal) {
                    return $given;
                }
            }
        }
        $charge->fill(['reported_outcome' => null, 'reported_at' => null]);
        $charge->save();
        $this->log->info('A contradicted charge was settled by hand', ['chargeId' => $charge->public_id, 'taken' => $taken]);

        return $this->fresh($charge);
    }

    /**
     * Record by hand a charge taken, in the operation's transaction, as one try, the last: under a savepoint,
     * so that where the purchase it pays is placed and a handler of its paid line throws, the savepoint is
     * rolled back and the charge is recorded again with nothing placed.
     *
     * @param  Charge  $charge  The charge, locked and read afresh.
     * @param  PaymentCharge  $answer  The charge as the admin states it was taken.
     */
    private function succeededByHand(Charge $charge, PaymentCharge $answer): void
    {
        try {
            $this->connections->connection()->transaction(function () use ($charge, $answer): void {
                $this->succeeded($charge, $answer, PurchasePlacing::TRIES, true);
            });
        } catch (PaidLineHandlerFailed $failed) {
            $this->handlerFailed($charge, $failed, PurchasePlacing::TRIES);
            $this->succeeded($this->fresh($charge), $answer, PurchasePlacing::TRIES, true, placeNothing: true);
        }
    }

    /**
     * Say at error that a handler of a purchase's paid line threw, so its recording is rolled back.
     *
     * @param  Charge  $charge  The charge.
     * @param  PaidLineHandlerFailed  $failed  What the ledger threw.
     * @param  int  $try  Which try it was, from 1.
     */
    private function handlerFailed(Charge $charge, PaidLineHandlerFailed $failed, int $try): void
    {
        $this->log->error('A handler of a purchase\'s paid line threw, and the charge is recorded again', ['chargeId' => $charge->public_id, 'try' => $try, 'lineType' => $failed->invoiceLine->type->value, 'thrown' => ($failed->getPrevious() ?? $failed)::class]);
    }

    /**
     * Tell again the follow-up of a charge settled whose follow-up failed, in a transaction of its own under
     * the charge's lock, only while none is recorded as told: so a follow-up is told once. Called outside
     * any transaction, by {@see TellChargeFollowUp}.
     *
     * @param  string  $chargeId  The charge's public id.
     * @return bool Whether it was told now: false for a charge gone, not settled, told already, or whose lock another holds.
     *
     * @throws \LogicException Inside a transaction.
     */
    public function tellAgain(string $chargeId): bool
    {
        if ($this->connections->connection()->transactionLevel() > 0) {
            throw new \LogicException('A charge\'s follow-up is told again in a transaction of its own.');
        }

        return $this->connections->connection()->transaction(function () use ($chargeId): bool {
            if (! $this->locks->takeForTransaction(self::lockOf($chargeId), self::LOCK_WAIT_SECONDS)) {
                return false;
            }
            $charge = Charge::query()->where('public_id', $chargeId)->lockForUpdate()->first();
            if ($charge === null || ! $charge->state->isSettled() || $charge->follow_up_told_at !== null) {
                return false;
            }
            $this->tell($charge);
            $this->log->info('A charge\'s follow-up was told again', ['chargeId' => $chargeId]);

            return true;
        });
    }

    /**
     * Send an order: drop it past its life, or read it again and commit `sending`, and ask the plugin.
     *
     * @param  Charge  $charge  The charge, ordered.
     * @param  int  $putBacks  How many times in a row it was put back.
     */
    private function send(Charge $charge, int $putBacks): void
    {
        if ($charge->payer_present && $this->pastLife($charge)) {
            $this->connections->connection()->transaction(function () use ($charge): void {
                $fresh = $this->fresh($charge);
                if ($fresh->state === PaymentsChargeState::Ordered) {
                    $this->drop($fresh, PaymentsDropReason::PastLife);
                }
            });

            return;
        }
        $payments = $this->plugin($charge, self::sendingWork($charge));
        if ($payments === null) {
            return;
        }
        $sending = $this->connections->connection()->transaction(function () use ($charge): bool {
            $this->lockPayer($charge);
            $fresh = $this->fresh($charge);
            if ($fresh->state !== PaymentsChargeState::Ordered) {
                return false;
            }
            $why = $this->reasonNotToSend($fresh);
            if ($why !== null) {
                $this->drop($fresh, $why);

                return false;
            }
            $fresh->fill(['state' => PaymentsChargeState::Sending, 'sent_at' => $this->clock->now(), 'first_sent_at' => $fresh->first_sent_at ?? $this->clock->now()]);
            $fresh->save();

            return true;
        });
        if (! $sending) {
            return;
        }
        $this->sendTo($charge, $payments, $putBacks);
    }

    /**
     * Ask the plugin for a charge committed as sending: charge its saved method, or complete its checkout
     * with the payer's entry, and record the answer.
     *
     * @param  Charge  $charge  The charge, in sending.
     * @param  GuardedPaymentPlugin  $payments  Its plugin, guarded.
     * @param  int  $putBacks  How many times in a row it was put back before.
     */
    private function sendTo(Charge $charge, GuardedPaymentPlugin $payments, int $putBacks): void
    {
        if ($charge->payment_method_id !== null) {
            $this->record($charge, $payments->chargeSavedMethod($this->request($charge)), $putBacks);

            return;
        }
        $completion = $this->completion($charge);
        if ($completion === null) {
            return;
        }
        $answer = $payments->completeCheckout($completion);
        if ($answer instanceof PaymentCheckoutOutcome) {
            $made = $answer->charge;
            $this->record($charge, $made ?? new PaymentOutcomeUnknown('paymentInterface.completeCheckout'), $putBacks, $answer->savedMethod);

            return;
        }
        $this->record($charge, $answer, $putBacks);
    }

    /**
     * Settle a charge sent or pending by reading it at its payment company by the system's own id; a charge sent
     * that the payment company does not have is read again as an order is and sent again, under the same key.
     *
     * @param  Charge  $charge  The charge.
     * @param  bool  $sendWhenNone  Whether a charge the payment company does not have is sent again: for one in `sending`.
     */
    private function settle(Charge $charge, bool $sendWhenNone): void
    {
        $payments = $this->plugin($charge, PluginWork::Past);
        if ($payments === null) {
            return;
        }
        $asked = $charge->payment_method_id !== null ? $this->request($charge) : $this->completion($charge);
        if ($asked === null) {
            return;
        }
        $read = $payments->settleCharge($asked);
        if ($read instanceof Refusal) {
            $this->log->warning('A charge could not be read at its payment company now, and is left as it was', ['chargeId' => $charge->public_id, 'state' => $charge->state->value, 'code' => $read->code->value]);

            return;
        }
        if ($read === null && $sendWhenNone) {
            $this->sendAgain($charge);

            return;
        }
        if ($read === null) {
            $this->log->warning('A pending charge is not at its payment company', ['chargeId' => $charge->public_id]);

            return;
        }
        $this->record($charge, $read, 0);
    }

    /**
     * Send again a charge in `sending` that its payment company never had: dropped where it was made with
     * the payer there and its life has passed, or where it is no longer one the order would make.
     *
     * @param  Charge  $charge  The charge, in sending.
     */
    private function sendAgain(Charge $charge): void
    {
        $again = $this->plugin($charge, self::sendingWork($charge));
        if ($again === null) {
            return;
        }
        $sending = $this->connections->connection()->transaction(function () use ($charge): bool {
            $this->lockPayer($charge);
            $fresh = $this->fresh($charge);
            if ($fresh->state !== PaymentsChargeState::Sending) {
                return false;
            }
            $why = $fresh->payer_present && $this->pastLife($fresh) ? PaymentsDropReason::PastLife : $this->reasonNotToSend($fresh);
            if ($why !== null) {
                $this->drop($fresh, $why);

                return false;
            }
            $fresh->fill(['sent_at' => $this->clock->now(), 'first_sent_at' => $fresh->first_sent_at ?? $this->clock->now()]);
            $fresh->save();

            return true;
        });
        if ($sending) {
            $this->sendTo($charge, $again, 0);
        }
    }

    /**
     * Why an order is no longer one to send, read again under the payer's lock; null to send it.
     *
     * @param  Charge  $charge  The charge, locked.
     */
    private function reasonNotToSend(Charge $charge): ?PaymentsDropReason
    {
        if ($charge->payment_method_id !== null) {
            $method = $this->methods->byKey($charge->payment_method_id);
            if ($method === null || $method->ended_at !== null) {
                return PaymentsDropReason::MethodEnded;
            }
        }
        $purchase = $this->placing->purchaseOfCharge($charge);
        if ($purchase !== null && ($purchase->completed_at !== null || $purchase->canceled_at !== null || $purchase->unfulfilled_reason !== null)) {
            return PaymentsDropReason::PurchaseClosed;
        }
        $parts = $this->parts($charge);
        if ($this->payerChanged($charge, $parts)) {
            return PaymentsDropReason::PayerChanged;
        }
        foreach ($parts as [, $line]) {
            if ($this->charger->isBilledElsewhere($line)) {
                return PaymentsDropReason::BilledElsewhere;
            }
        }
        if ($this->endedTerms->firstEnded(array_map(static fn (array $part): InvoiceLine => $part[1], $parts)) !== null) {
            return PaymentsDropReason::TermEnded;
        }
        $figures = $this->reader->figures(array_map(static fn (array $part): int => $part[1]->id, $parts));
        foreach ($parts as [$part, $line]) {
            if (! isset($figures[$line->id]) || $figures[$line->id]->owed() < $part->amount) {
                return PaymentsDropReason::OwesLess;
            }
        }

        return null;
    }

    /**
     * Whether an invoice a charge pays is no longer its payer's to pay (MEM-2, PAY-16): a household's
     * invoice whose household's payer changed since the charge was ordered. Who pays each is read under a
     * shared lock of its household's row, so a change of payer and the read before a send never overlap:
     * the change waits for the send, or the send reads the new payer and is dropped. A charge of no payer
     * on record has none to change.
     *
     * @param  Charge  $charge  The charge, locked.
     * @param  list<array{0: ChargeLine, 1: InvoiceLine}>  $parts  Its parts with the lines they pay.
     */
    private function payerChanged(Charge $charge, array $parts): bool
    {
        if ($charge->person_id === null) {
            return false;
        }
        $invoices = Invoice::query()->whereIn('id', array_map(static fn (array $part): int => $part[1]->invoice_id, $parts))->orderBy('id')->get();
        foreach ($invoices as $invoice) {
            if ($this->reader->lockedPayerKey($invoice) !== $charge->person_id) {
                return true;
            }
        }

        return false;
    }

    /**
     * Record what the plugin answered. Where the purchase a charge that succeeded pays could not be placed
     * on a try that was not the last, or was placed and a handler of its paid line threw, the whole
     * transaction is rolled back and the same answer recorded again, {@see PurchasePlacing::TRIES} times in
     * all; where the handler threw on the last, it is recorded once more with nothing placed, so the purchase
     * ends unfulfilled and its payment is refunded. A process that dies between leaves the charge as it was,
     * for the settling job to read and record again from the start.
     *
     * @param  Charge  $charge  The charge.
     * @param  PaymentCharge|PaymentOutcomeUnknown|Refusal  $answer  What it answered.
     * @param  int  $putBacks  How many times in a row it was put back before this call.
     * @param  ?PaymentSavedMethod  $saved  The method a checkout's completion saved at the payment company; null for none.
     */
    private function record(Charge $charge, PaymentCharge|PaymentOutcomeUnknown|Refusal $answer, int $putBacks, #[\SensitiveParameter] ?PaymentSavedMethod $saved = null): void
    {
        if ($answer instanceof PaymentOutcomeUnknown) {
            $this->log->warning('A charge\'s outcome is not known, and it is left to be settled by reading it', ['chargeId' => $charge->public_id, 'action' => $answer->action]);

            return;
        }
        for ($try = 1; $try <= PurchasePlacing::TRIES; $try++) {
            try {
                $this->recordOnce($charge, $answer, $putBacks, $saved, $try);

                return;
            } catch (PlacingFailed) {
                // The whole transaction was rolled back: the same answer is recorded again, from the start.
                continue;
            } catch (PaidLineHandlerFailed $failed) {
                $this->handlerFailed($charge, $failed, $try);

                continue;
            }
        }
        // Every try placed the purchase and its paid line's handler threw: nothing of it is placed now.
        $this->recordOnce($charge, $answer, $putBacks, $saved, PurchasePlacing::TRIES, true);
    }

    /**
     * Record what the plugin answered, in one transaction: one try of {@see record()}.
     *
     * @param  Charge  $charge  The charge.
     * @param  PaymentCharge|Refusal  $answer  What it answered.
     * @param  int  $putBacks  How many times in a row it was put back before this call.
     * @param  ?PaymentSavedMethod  $saved  The method a checkout's completion saved at the payment company; null for none.
     * @param  int  $try  Which try this is, from 1.
     * @param  bool  $placeNothing  Whether the purchase it pays is ended unfulfilled with nothing placed.
     *
     * @throws PlacingFailed When placing the purchase it pays failed on a try that is not the last, after the transaction is rolled back.
     * @throws PaidLineHandlerFailed When the purchase it pays was placed and a handler of its paid line threw, after the transaction is rolled back.
     */
    private function recordOnce(Charge $charge, PaymentCharge|Refusal $answer, int $putBacks, #[\SensitiveParameter] ?PaymentSavedMethod $saved, int $try, bool $placeNothing = false): void
    {
        $this->connections->connection()->transaction(function () use ($charge, $answer, $putBacks, $saved, $try, $placeNothing): void {
            if ($answer instanceof PaymentCharge && $answer->outcome === PaymentOutcome::Succeeded) {
                // A purchase's type takes its own locks before any payer's, the order every path keeps.
                $this->placing->lockForCharge($charge);
                $this->lockPayerRows($charge);
            } else {
                // What follows a charge that did not succeed may void its lines and order a charge again.
                $this->lockPayer($charge);
            }
            $fresh = $this->fresh($charge);
            if ($fresh->state->isSettled()) {
                return;
            }
            if ($answer instanceof Refusal) {
                $this->refused($fresh, $answer, $putBacks);

                return;
            }
            match ($answer->outcome) {
                PaymentOutcome::Succeeded => $this->succeeded($fresh, $answer, $try, $try >= PurchasePlacing::TRIES, $saved, $placeNothing),
                PaymentOutcome::Pending => $this->pending($fresh, $answer),
                PaymentOutcome::Failed => $this->failed($fresh, $answer->failureReason ?? PaymentFailureReason::CompanyFault, $answer->detail),
            };
        });
    }

    /**
     * A refusal: nothing was done. One the plugin may take later puts the order back and pushes it again
     * soon, a few times, and fails it, to be tried again later, once an order made with the payer there
     * has had those tries or any order is past the setting's age; any other can never be made.
     *
     * @param  Charge  $charge  The charge, locked.
     * @param  Refusal  $refusal  The refusal.
     * @param  int  $putBacks  How many times in a row it was put back before.
     */
    private function refused(Charge $charge, Refusal $refusal, int $putBacks): void
    {
        if ($refusal->code !== RefusalCode::Unavailable) {
            $this->failed($charge, PaymentFailureReason::NeverWorks, $refusal->code->value);

            return;
        }
        $now = CarbonImmutable::instance($this->clock->now());
        $givenUp = $charge->ordered_at->addSeconds($this->settings->integer(PaymentsSettings::ORDERED_GIVE_UP_AFTER_SECONDS)) < $now;
        if ($givenUp || ($charge->payer_present && $putBacks >= self::QUICK_TRIES)) {
            $this->failed($charge, PaymentFailureReason::TryAgainLater, $refusal->code->value);

            return;
        }
        $charge->state = PaymentsChargeState::Ordered;
        $charge->save();
        if ($putBacks < self::QUICK_TRIES) {
            $this->jobs->dispatch((new CarryOutCharge($charge->public_id, $putBacks + 1))->onQueue($this->queue->name)->delay(self::QUICK_TRY_SECONDS * 2 ** $putBacks));
        }
        $context = ['chargeId' => $charge->public_id, 'putBacks' => $putBacks + 1, 'orderedAt' => $charge->ordered_at->format(\DATE_ATOM)];
        if ($charge->ordered_at->addSeconds($this->settings->integer(PaymentsSettings::SETTLE_SENDING_AFTER_SECONDS)) < $now) {
            $this->log->error('A charge its payment company keeps not taking is ordered again', $context);

            return;
        }
        $this->log->warning('A charge was not taken now, and is ordered again', $context);
    }

    /**
     * A charge that succeeded: on the ledger as a payment of its lines on the day its company took it, each
     * paid up to its part and the rest kept as a credit awaiting a decision, or kept whole that way with the
     * purchase's reason where its purchase could not be placed (PAY-24); for the person kept where its payer
     * was merged; what it could not apply ordered at once to be refunded to the method that paid
     * ({@see AutomaticRefunds::ofUnapplied()}); and its follow-up told under a savepoint. Where its purchase
     * was placed in this transaction, a handler of its paid line that throws is thrown on, so nothing of the
     * purchase is left both given and unpaid.
     *
     * @param  Charge  $charge  The charge, locked.
     * @param  PaymentCharge  $answer  What the plugin answered.
     * @param  int  $try  Which try of recording it this is, from 1.
     * @param  bool  $last  Whether it is the last try, on which a purchase that cannot be placed ends unfulfilled.
     * @param  ?PaymentSavedMethod  $saved  The method a checkout's completion saved; null for none.
     * @param  bool  $placeNothing  Whether the purchase it pays is ended unfulfilled with nothing placed.
     *
     * @throws \LogicException When the ledger refuses the payment, which it does only for another currency, or
     *                         a purchase that could not be placed keeps no reason.
     * @throws PlacingFailed When the purchase it pays could not be placed on a try that is not the last.
     * @throws PaidLineHandlerFailed When the purchase it pays was placed now and a handler of its paid line threw.
     */
    private function succeeded(Charge $charge, PaymentCharge $answer, int $try, bool $last, #[\SensitiveParameter] ?PaymentSavedMethod $saved = null, bool $placeNothing = false): void
    {
        $placedBefore = $this->placing->purchaseOfCharge($charge)?->completed_at !== null;
        $placed = $this->placing->placeForCharge($charge, $try, $last, $placeNothing);
        $notPlaced = $placed === false ? ($this->placing->purchaseOfCharge($charge)->unfulfilled_reason ?? throw new \LogicException('A purchase that could not be placed keeps why.')) : null;
        $ordered = [];
        $parts = [];
        foreach ($this->parts($charge) as [$part, $line]) {
            $ordered[] = $line;
            $parts[$line->id] = $part->amount;
        }
        $plugin = $this->methods->pluginIdOf($charge->plugin_id);
        $payer = Person::query()->whereKey($charge->person_id)->firstOrFail();
        do {
            $payment = new NewPayment($payer, new Money($charge->amount, $charge->currency), LedgerPaymentMethod::Plugin, $charge->public_id, $this->days->dayOf($answer->at), $ordered, pluginId: $plugin, upTo: $parts, restAwaitsDecision: true, handlerFaultThrows: $placed === true && ! $placedBefore);
            $recorded = $this->lockLedgerOf($payer, $ordered) ? ($notPlaced === null ? $this->ledger->recordPayment($payment) : $this->ledger->recordAwaitingDecision($payment, $notPlaced)) : StandardRefusals::notFound();
            $kept = $recorded instanceof Refusal && $recorded->code === RefusalCode::NotFound ? $this->keptOf($payer) : null;
            if ($kept !== null) {
                $this->log->info('A charge\'s payer was merged, and its payment is recorded for the person kept', ['chargeId' => $charge->public_id]);
                $payer = $kept;
            }
        } while ($kept !== null);
        if ($recorded instanceof Refusal) {
            throw new \LogicException("The ledger refused a charge that succeeded: {$recorded->devMessage}");
        }
        // A charge that failed and is settled by hand as taken keeps no reason it failed.
        $charge->fill(['state' => PaymentsChargeState::Succeeded, 'company_reference' => $answer->companyReference, 'detail' => $answer->detail, 'failure_reason' => null, 'settled_at' => $this->clock->now()]);
        $charge->save();
        // What the payment could not apply goes back at once to the method that paid (PAY-24).
        $this->refunds->ofUnapplied($recorded);
        $this->entries->clearForCharge($charge);
        if ($saved !== null) {
            $this->saveEntered($charge, $payer, $saved);
        }
        try {
            $this->connections->connection()->transaction(function () use ($charge): void {
                $this->tell($charge);
            });
        } catch (\Throwable $thrown) {
            $charge->refresh();
            // Pushed in this transaction, so it is there once the payment is committed, and never without it.
            $this->jobs->dispatch((new TellChargeFollowUp($charge->public_id))->onQueue($this->queue->name));
            $this->log->error('A charge\'s follow-up failed after it succeeded; the payment is kept', ['chargeId' => $charge->public_id, 'thrown' => $thrown::class, 'triedAgain' => true]);
        }
        $this->log->info('Charge succeeded', ['chargeId' => $charge->public_id, 'paymentId' => $recorded->public_id, 'placed' => $placed]);
    }

    /**
     * A charge the payment company took and has not settled.
     *
     * @param  Charge  $charge  The charge, locked.
     * @param  PaymentCharge  $answer  What the plugin answered.
     */
    private function pending(Charge $charge, PaymentCharge $answer): void
    {
        $charge->fill(['state' => PaymentsChargeState::Pending, 'company_reference' => $answer->companyReference, 'detail' => $answer->detail]);
        $charge->save();
        $this->log->info('Charge pending at its payment company', ['chargeId' => $charge->public_id]);
    }

    /**
     * A charge that failed: announced, and its follow-up told.
     *
     * @param  Charge  $charge  The charge, locked.
     * @param  PaymentFailureReason  $reason  Why.
     * @param  ?string  $detail  The payment company's own code, or the refusal's.
     */
    private function failed(Charge $charge, PaymentFailureReason $reason, ?string $detail): void
    {
        $charge->fill(['state' => PaymentsChargeState::Failed, 'failure_reason' => $reason, 'detail' => $detail, 'settled_at' => $this->clock->now()]);
        $charge->save();
        $this->entries->clearForCharge($charge);
        $payer = Person::query()->whereKey($charge->person_id)->value('public_id');
        $this->hooks->announce(HookName::PaymentFailed, ['chargeId' => $charge->public_id, 'personId' => is_string($payer) ? $payer : null, 'reason' => $reason->value]);
        $this->tell($charge);
        $this->log->info('Charge failed', ['chargeId' => $charge->public_id, 'reason' => $reason->value]);
    }

    /**
     * A charge dropped with nothing taken: its reason kept as its detail, and its follow-up told.
     *
     * @param  Charge  $charge  The charge, locked, ordered or in sending with none at its company.
     * @param  PaymentsDropReason  $why  Why.
     */
    private function drop(Charge $charge, PaymentsDropReason $why): void
    {
        $charge->fill(['state' => PaymentsChargeState::Dropped, 'detail' => $why->value, 'settled_at' => $this->clock->now()]);
        $charge->save();
        $this->entries->clearForCharge($charge);
        $this->tell($charge);
        $this->log->info('Charge dropped unsent', ['chargeId' => $charge->public_id, 'reason' => $why->value]);
    }

    /**
     * Tell a charge's follow-up how it ended, and record the moment it was told, in the same transaction.
     *
     * @param  Charge  $charge  The charge, locked, settled.
     */
    private function tell(Charge $charge): void
    {
        $this->followUps->tell($charge);
        $charge->follow_up_told_at = CarbonImmutable::instance($this->clock->now());
        $charge->save();
    }

    /**
     * Save the method a checkout's completion saved at the payment company, as its checkout asks: as the
     * payer's saved method, or in place of the saved one, under a savepoint, so a save refused or one that
     * throws never undoes the payment received.
     *
     * @param  Charge  $charge  The charge, succeeded.
     * @param  Person  $payer  Whose method it is: the person the payment was recorded for.
     * @param  PaymentSavedMethod  $saved  The method the plugin saved.
     */
    private function saveEntered(Charge $charge, Person $payer, #[\SensitiveParameter] PaymentSavedMethod $saved): void
    {
        $saving = $this->entries->methodSavingOf($charge);
        $plugin = $this->methods->installedPlugin($charge->plugin_id);
        if (! $saving->saves() || $plugin === null) {
            $this->log->warning('A method a checkout\'s plugin saved is not kept, since its checkout saves none', ['chargeId' => $charge->public_id]);

            return;
        }
        try {
            $made = $saving === CheckoutMethodSaving::Replace ? $this->methods->replace($payer, $plugin, $saved) : $this->methods->save($payer, $plugin, $saved);
        } catch (\Throwable $thrown) {
            $this->log->error('The method a checkout entered could not be saved after its charge succeeded; the payment is kept', ['chargeId' => $charge->public_id, 'thrown' => $thrown::class]);
            $this->removeUnsaved($charge, $plugin, $saved);

            return;
        }
        if ($made instanceof Refusal) {
            $this->log->warning('The method a checkout entered was not saved', ['chargeId' => $charge->public_id, 'code' => $made->code->value]);
            $this->removeUnsaved($charge, $plugin, $saved);

            return;
        }
        $this->log->info('The method a checkout entered is saved', ['chargeId' => $charge->public_id, 'paymentMethodId' => $made->public_id]);
    }

    /**
     * Order the removal at its payment company of a method a checkout entered that was not saved here, so
     * the company holds no card that nothing here names (PAY-9). A removal that cannot be ordered is logged
     * at error, for an admin, and the payment is kept.
     *
     * @param  Charge  $charge  The charge whose checkout entered it.
     * @param  InstalledPlugin  $plugin  Its plugin.
     * @param  PaymentSavedMethod  $saved  What the company saved.
     */
    private function removeUnsaved(Charge $charge, InstalledPlugin $plugin, #[\SensitiveParameter] PaymentSavedMethod $saved): void
    {
        try {
            $this->methods->orderRemovalOfToken($plugin, $saved);
        } catch (\Throwable $thrown) {
            $this->log->error('The removal of a method a checkout entered and that was not saved could not be ordered', ['chargeId' => $charge->public_id, 'thrown' => $thrown::class]);
        }
    }

    /**
     * The completion a charge with a payer's entry is sent and settled with; null, said at error, where
     * its entry is gone, which leaves the charge as it is for an admin.
     *
     * @param  Charge  $charge  The charge.
     */
    private function completion(Charge $charge): ?PaymentCheckoutCompletion
    {
        $completion = $this->entries->completionOfCharge($charge);
        if ($completion === null) {
            $this->log->error('A charge with a payer\'s entry has no entry to complete its checkout with, and waits', ['chargeId' => $charge->public_id, 'state' => $charge->state->value]);
        }

        return $completion;
    }

    /**
     * What a charge's plugin is asked for when it is sent: a saved method's charge is ongoing work, and a
     * checkout's completion is new.
     *
     * @param  Charge  $charge  The charge.
     */
    private static function sendingWork(Charge $charge): PluginWork
    {
        return $charge->payment_method_id === null ? PluginWork::New : PluginWork::Ongoing;
    }

    /**
     * The person a payer was merged into, following each merge; null for a payer who still stands.
     *
     * @param  Person  $payer  The payer.
     */
    private function keptOf(Person $payer): ?Person
    {
        $standing = Person::query()->whereKey($payer->id)->first();
        $into = $standing?->merged_into_person_id;

        return $into === null ? null : Person::query()->whereKey($into)->first();
    }

    /**
     * Take, before the payment is recorded, the ledger lock and then the row of every payer of the charge's
     * lines and of its payer, in the order of their keys, the payer's own row taken as a payment takes it
     * ({@see Ledger::lockPayersOf()}): so the refund ordered at once after it takes the same locks again,
     * never in another order.
     *
     * @param  Person  $payer  Who the payment is recorded for.
     * @param  list<InvoiceLine>  $lines  The charge's lines.
     * @return bool False where one of them was merged into another person meanwhile, which the caller
     *              answers as the ledger answers it, by recording it for the person kept.
     *
     * @throws \RuntimeException When another write holds a lock too long.
     */
    private function lockLedgerOf(Person $payer, array $lines): bool
    {
        try {
            $this->ledger->lockPayersOf($lines, [$payer->id], $payer->id);
        } catch (PayerNoLongerStands) {
            return false;
        }

        return true;
    }

    /**
     * Take the charge's payer's lock over their methods and charges ({@see Ledger::lockToCharge()}), then
     * the ledger lock and then the row of the charge's payer and of every payer of its lines before the
     * charge's own, in the order of their keys, the payer's row taken as a payment takes it
     * ({@see Ledger::lockPayersOf()}), for a charge whose payment is to be recorded: the one order of the
     * ledger's locks, which a merge, a billing run and another charge whose lines name this payer keep too.
     * Where one of them was merged meanwhile, the payer's row alone is read shared, as for any other
     * outcome, and the recording finds the person kept.
     *
     * @param  Charge  $charge  The charge.
     */
    private function lockPayerRows(Charge $charge): void
    {
        $payer = Charge::query()->whereKey($charge->id)->value('person_id');
        if (! is_int($payer)) {
            // A purchase's charge before its buyer is on record has no payer and no lines yet.
            return;
        }
        // Before any ledger lock: placing the purchase raises a line that orders a charge, and saving the
        // method a checkout entered writes the payer's methods, and both take this lock again.
        $this->ledger->lockToCharge($payer);
        try {
            $this->ledger->lockPayersOf(array_map(static fn (array $pair): InvoiceLine => $pair[1], $this->parts($charge)), [$payer], $payer);
        } catch (PayerNoLongerStands) {
            $this->lockPayerRow($charge);
        }
    }

    /**
     * The charge's parts with the lines they pay, in order.
     *
     * @param  Charge  $charge  The charge.
     * @return list<array{0: ChargeLine, 1: InvoiceLine}>
     */
    private function parts(Charge $charge): array
    {
        $parts = array_values(ChargeLine::query()->where('charge_id', $charge->id)->orderBy('position')->get()->all());
        $lines = InvoiceLine::query()->whereIn('id', array_map(static fn (ChargeLine $part): int => $part->invoice_line_id, $parts))->get()->keyBy('id');
        $paired = [];
        foreach ($parts as $part) {
            $line = $lines->get($part->invoice_line_id);
            if ($line instanceof InvoiceLine) {
                $paired[] = [$part, $line];
            }
        }

        return $paired;
    }

    /**
     * The charge's plugin, guarded, for the work; null where it is not handed out now, which leaves the
     * charge as it is.
     *
     * @param  Charge  $charge  The charge.
     * @param  PluginWork  $work  What it is wanted for.
     */
    private function plugin(Charge $charge, PluginWork $work): ?GuardedPaymentPlugin
    {
        $installed = $this->methods->installedPlugin($charge->plugin_id);
        $handed = $installed === null ? null : $this->registry->paymentPlugin($installed, $work);
        if (! $handed instanceof GuardedPaymentPlugin) {
            $this->log->warning('A charge\'s plugin is not handed out now, and the charge waits', ['chargeId' => $charge->public_id, 'state' => $charge->state->value]);

            return null;
        }

        return $handed;
    }

    /**
     * What the plugin is asked: the charge under its own id, and the key made from it. A renewal's charge and
     * a recovery case's retry of one are one of a series on a fixed interval, and are sent as recurring.
     *
     * @param  Charge  $charge  The charge.
     *
     * @throws \LogicException For a charge with no saved method, which is sent by its checkout's completion.
     */
    private function request(Charge $charge): PaymentChargeRequest
    {
        $method = $this->methods->byKey($charge->payment_method_id);
        if ($method === null) {
            throw new \LogicException('A charge of a saved method names its method.');
        }

        return new PaymentChargeRequest($charge->public_id, 'charge:'.$charge->public_id, $this->methods->tokenOf($method), new Money($charge->amount, $charge->currency), $charge->description, in_array($charge->origin, self::RECURRING_ORIGINS, true));
    }

    /**
     * Take the payer's lock over their methods and charges for the transaction, so a removal of the
     * method and the read before a send never overlap, with that of whoever pays each line's invoice now,
     * then the ledger lock of every payer of the charge's lines and of those payers, and then the payer's
     * row under a shared lock: the ledger's one order
     * ({@see Ledger}), for a charge that is sent, dropped or settled as not taken, whose follow-ups may void
     * its lines and order a charge again.
     *
     * @param  Charge  $charge  The charge.
     *
     * @throws \RuntimeException When another write holds it too long.
     */
    private function lockPayer(Charge $charge): void
    {
        $payer = Charge::query()->whereKey($charge->id)->value('person_id');
        if (! is_int($payer)) {
            // A purchase's charge before its buyer is on record has no payer to lock.
            return;
        }
        $lines = array_map(static fn (array $pair): InvoiceLine => $pair[1], $this->parts($charge));
        // Who pays each line's invoice now too, as read before any lock: a charge dropped as its payer
        // changed is ordered again of them in this transaction.
        $payers = [$payer];
        foreach (Invoice::query()->whereIn('id', array_map(static fn (InvoiceLine $line): int => $line->invoice_id, $lines))->get() as $invoice) {
            $payers[] = $invoice->presentPayerKey();
        }
        $payers = array_values(array_unique($payers));
        sort($payers);
        foreach ($payers as $key) {
            if (! $this->locks->takeForTransaction(PaymentMethods::personLock($key), self::PAYER_LOCK_WAIT_SECONDS)) {
                throw new \RuntimeException('Another write of this payer\'s payment methods took too long.');
            }
        }
        $this->ledger->lockLedgersOf($lines, $payers);
        $this->lockPayerRow($charge);
    }

    /**
     * Read the payer's row under a shared lock before the charge's own, after any ledger lock, in the
     * order a merge takes them, so a merge moving the charge and the recording of its outcome wait on each
     * other and never deadlock.
     *
     * @param  Charge  $charge  The charge.
     */
    private function lockPayerRow(Charge $charge): void
    {
        $payer = Charge::query()->whereKey($charge->id)->value('person_id');
        Person::query()->whereKey($payer)->sharedLock()->first();
    }

    /**
     * The charge as it stands now, locked for the transaction.
     *
     * @param  Charge  $charge  The charge.
     */
    private function fresh(Charge $charge): Charge
    {
        return Charge::query()->whereKey($charge->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Whether a charge in sending was last sent longer ago than the setting, so the call that sent it is
     * over and it may be settled by reading it.
     *
     * @param  Charge  $charge  The charge.
     */
    private function sentLongAgo(Charge $charge): bool
    {
        $after = $this->settings->integer(PaymentsSettings::SETTLE_SENDING_AFTER_SECONDS);

        return $charge->sent_at === null || $charge->sent_at->addSeconds($after) < CarbonImmutable::instance($this->clock->now());
    }

    /**
     * Whether an order made with the payer there has waited past its life.
     *
     * @param  Charge  $charge  The charge.
     */
    private function pastLife(Charge $charge): bool
    {
        $life = $this->settings->integer(PaymentsSettings::PAYER_PRESENT_LIFE_SECONDS);

        return $charge->ordered_at->addSeconds($life) < CarbonImmutable::instance($this->clock->now());
    }
}
