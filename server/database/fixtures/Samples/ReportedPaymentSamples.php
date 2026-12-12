<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Integrations\PluginState;
use App\Enums\Integrations\SubscriptionReportType;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\InvoiceLine;
use App\Models\LegacySubscriptions\HeldPayment;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Integrations\PluginRegistry;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\Charger;
use App\Services\Payments\ChargeWorker;
use App\Services\Payments\PaymentMethods;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Payments\ChargeOrder;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * A chapter of the sample set: what the development payment plugin reports, so the treasurer's task lists
 * have items (docs/design.md PAY-11, PAY-55). Three members who hold a saved card paid through it at the
 * real now: two the next term of their membership, one a seat in a class; and each payment was disputed
 * with their bank, reported as the plugin's incoming call hands a dispute to the core, one of them today
 * and two a few days ago. A payment the plugin took for a subscription it runs itself, from an address
 * that matches nobody, is held for the treasurer.
 *
 * It runs only where the development payment plugin is in use, which the chapter of saved cards puts it
 * in on a developer's machine, outside any transaction, as a charge is carried out. A member whose charge
 * the set made is left as they are, and a payment held is held once, so a load after the first adds
 * nothing. A member whose next term is not paid now, since their membership has lapsed or ended since an
 * earlier load, is passed over. What it did is said in one line of the load's output.
 */
final class ReportedPaymentSamples implements SampleChapterOutside
{
    /** The development payment plugin, by its manifest's name. */
    private const string PLUGIN = 'SamplePayments';

    /** The members whose payment was disputed, by roster number: what they paid for, and how many days ago the dispute was opened. */
    private const array DISPUTED = [3 => ['membership', 0], 72 => ['membership', 4], 4 => ['seat', 2]];

    /** The subscription the plugin runs itself whose payment matched nobody: its id, the payment's, and the address. */
    private const array UNMATCHED = ['sample-sub-unmatched', 'sample-subpay-unmatched', 'former.subscriber@example.org'];

    /** The amount of the payment held. */
    private const int UNMATCHED_AMOUNT = 5000;

    /** What the load's line says it did. */
    private string $did = 'reported payments: none, since the development payment plugin is not in use on this machine';

    /**
     * @param  PluginRegistry  $registry  The plugins on this machine.
     * @param  Ledger  $ledger  Raises what each member pays.
     * @param  LedgerReader  $reader  Its lines, and the seat a class taker paid for.
     * @param  Charger  $charger  Orders each charge to the saved card.
     * @param  ChargeWorker  $worker  Carries it out, as the job queue's worker does.
     * @param  PaymentMethods  $methods  Whether a member holds a saved card.
     * @param  PaymentReports  $payments  Takes the reports of the disputes.
     * @param  SubscriptionReports  $subscriptions  Takes the report of the payment that matched nobody.
     * @param  MembershipStatuses  $statuses  Each member's membership and last paid day.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  ConnectionInterface  $database  The transaction of each write.
     */
    public function __construct(
        private readonly PluginRegistry $registry,
        private readonly Ledger $ledger,
        private readonly LedgerReader $reader,
        private readonly Charger $charger,
        private readonly ChargeWorker $worker,
        private readonly PaymentMethods $methods,
        private readonly PaymentReports $payments,
        private readonly SubscriptionReports $subscriptions,
        private readonly MembershipStatuses $statuses,
        private readonly SettingsReader $settings,
        private readonly ConnectionInterface $database,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'reportedPayments';
    }

    /**
     * What it holds, and what it did.
     */
    #[\Override]
    public function words(): string
    {
        return $this->did;
    }

    /**
     * Nothing at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Nothing through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * Nothing more as the load catches up.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Charge and dispute each member's payment, and hold the payment that matched nobody, at the real now.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function outside(SampleContext $context): int
    {
        $plugin = $this->plugin();
        if ($plugin === null) {
            return 0;
        }
        $this->did = 'disputes and a payment held for no member, as the development payment plugin reports them';
        $inSet = [];
        foreach (SampleRoster::of($context->size) as $sample) {
            $inSet[$sample->number] = true;
        }
        $made = 0;
        foreach (self::DISPUTED as $number => [$what, $daysAgo]) {
            $person = $context->people[$number] ?? null;
            if (! isset($inSet[$number]) || $person === null || $this->methods->savedFor($person) === null
                || (new Charge)->newQuery()->where('origin_key', self::originKey($person))->exists()) {
                continue;
            }
            $made += $this->disputed($context, $plugin, $person, $what, $daysAgo);
        }

        return $made + $this->unmatched($context, $plugin);
    }

    /**
     * Charge a member's saved card for the next term of their membership or a seat in a class, carry it
     * out, and report it disputed.
     *
     * @param  SampleContext  $context  The load.
     * @param  InstalledPlugin  $plugin  The development payment plugin, on record.
     * @param  Person  $person  The member.
     * @param  string  $what  `membership` or `seat`.
     * @param  int  $daysAgo  How many days ago the dispute was opened.
     * @return int How many records it made.
     */
    private function disputed(SampleContext $context, InstalledPlugin $plugin, Person $person, string $what, int $daysAgo): int
    {
        // A charge refused because what it is for has ended (a membership that has lapsed since an
        // earlier load) is passed over, its invoice undone with it.
        $this->database->beginTransaction();
        try {
            $charge = $this->charge($context, $person, $what);
            if (! $charge instanceof Charge) {
                $this->database->rollBack();

                return 0;
            }
            $this->database->commit();
        } catch (\Throwable $failed) {
            $this->database->rollBack();

            throw $failed;
        }
        $this->worker->carryOut($charge->public_id);
        $settled = (new Charge)->newQuery()->whereKey($charge->id)->first();
        if ($settled?->state !== PaymentsChargeState::Succeeded || $settled->provider_reference === null) {
            return 1;
        }
        $at = CarbonImmutable::instance($context->now)->subDays($daysAgo)->toDateTimeImmutable();
        $this->database->transaction(fn (): true|Refusal => $this->payments->record($plugin, new PaymentReport(
            PaymentReportType::Dispute,
            'sample-dp-'.$settled->public_id,
            $at,
            chargeProviderReference: $settled->provider_reference,
            amount: new Money($settled->amount, $settled->currency),
            disputeStatus: PaymentDisputeState::Opened,
        )));

        return 2;
    }

    /**
     * Raise the invoice for the next term of a member's membership or a seat in a class, and charge the
     * member's saved card for it, inside the caller's transaction.
     *
     * @param  SampleContext  $context  The load.
     * @param  Person  $person  The member.
     * @param  string  $what  `membership` or `seat`.
     * @return ?Charge The charge; null when there is nothing to charge, or what it is for has ended.
     *
     * @throws \LogicException When the ledger or the charger refuses it for any other reason.
     */
    private function charge(SampleContext $context, Person $person, string $what): ?Charge
    {
        $item = $what === 'seat' ? $this->seat() : $this->nextTerm($context, $person);
        if ($item === null) {
            return null;
        }
        // The charge is ordered in this transaction: its lock comes before the raise's, the ledger's one order.
        $this->ledger->lockToCharge($person->id);
        $invoice = self::accepted($this->ledger->raise(new NewInvoice($person, $what === 'seat' ? LedgerInvoiceType::ByHand : LedgerInvoiceType::Renewal, [new PricedLine($item)], $context->today())));
        $lines = array_values(array_filter($this->reader->linesOf($invoice), static fn (InvoiceLine $line): bool => $line->amount > 0));
        $charge = $this->charger->chargeSavedPaymentMethod(new ChargeOrder($person, $lines, PaymentsChargeOrigin::InvoicePayment, $item->words, false, self::originKey($person)));
        if ($charge instanceof Refusal && $charge->code === RefusalCode::TermEnded) {
            return null;
        }

        return self::accepted($charge);
    }

    /**
     * The next term of a member's membership, from the day after their last paid day; null where they
     * hold none or have no paid day.
     *
     * @param  SampleContext  $context  The load.
     * @param  Person  $person  The member.
     */
    private function nextTerm(SampleContext $context, Person $person): ?DueItem
    {
        $membership = $this->statuses->getStatusNow($person)->membership;
        $through = $membership === null ? null : $this->statuses->getDetailsByMembership([$membership])[$membership->id]->paidThrough();
        $plan = null;
        foreach ($context->plans as $one) {
            if ($one->id === $membership?->plan_id) {
                $plan = $one;
            }
        }
        if ($membership === null || $through === null || $plan === null) {
            return null;
        }
        $start = CarbonImmutable::parse($through)->addDay();
        $end = ($plan->term === PlanTerm::Yearly ? $start->addYearNoOverflow() : $start->addMonthNoOverflow())->subDay();

        return new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, sprintf(SampleSetWords::REASONS['term'], $plan->name, $start->format('Y-m-d'), $end->format('Y-m-d')), $plan->price(), new LineTerm($start->format('Y-m-d'), $end->format('Y-m-d')));
    }

    /**
     * A seat in the class a sample class taker paid for first, at what they paid; null where none did.
     */
    private function seat(): ?DueItem
    {
        $line = (new InvoiceLine)->newQuery()->where('type', InvoiceLineType::ClassSeat->value)->where('amount', '>', 0)->orderBy('id')->first();

        return $line === null ? null : new DueItem(InvoiceLineType::ClassSeat, $line->for_record, $line->words, new Money($line->amount, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY)));
    }

    /**
     * Hold the payment the plugin took for a subscription it runs itself that matched nobody, once.
     *
     * @param  SampleContext  $context  The load.
     * @param  InstalledPlugin  $plugin  The development payment plugin, on record.
     * @return int How many payments it held.
     */
    private function unmatched(SampleContext $context, InstalledPlugin $plugin): int
    {
        [$subscription, $payment, $address] = self::UNMATCHED;
        if ((new HeldPayment)->newQuery()->where('payment_reference', $payment)->exists()) {
            return 0;
        }
        $money = new Money(self::UNMATCHED_AMOUNT, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY));
        self::accepted($this->subscriptions->record($plugin, new SubscriptionReport(SubscriptionReportType::PaymentReceived, $subscription, CarbonImmutable::instance($context->now)->subDays(3)->toDateTimeImmutable(), $payment, amount: $money, intervalMonths: 1, payerAddress: $address)));

        return 1;
    }

    /**
     * The development payment plugin, where it is in use and on record; null otherwise.
     */
    private function plugin(): ?InstalledPlugin
    {
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->manifest->capability === Capability::PaymentInterface && $plugin->manifest->name === self::PLUGIN && $plugin->state === PluginState::InUse && $plugin->recordId !== null) {
                return $plugin;
            }
        }

        return null;
    }

    /**
     * What made a member's charge, so it is made once.
     *
     * @param  Person  $person  The member.
     */
    private static function originKey(Person $person): string
    {
        return 'sample-disputed:'.$person->public_id;
    }

    /**
     * What a part answered, where it did not refuse.
     *
     * @template TAnswer
     *
     * @param  TAnswer|Refusal  $result  The answer.
     * @return TAnswer
     *
     * @throws \LogicException When it refused.
     */
    private static function accepted(mixed $result): mixed
    {
        if ($result instanceof Refusal) {
            throw new \LogicException("A sample payment report was refused: {$result->devMessage}");
        }

        return $result;
    }
}
