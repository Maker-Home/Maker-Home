<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\SettingsReader;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerExternalMethod;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PlanTerm;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaidLineHandlers;
use App\Support\ActedBy;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * The seventh chapter of the sample set: a year of money. Each term a member pays is an invoice with a
 * line for the membership's term, a payment, and the paid days it gives: where a handler for a
 * membership's term is registered with the ledger, paying the invoice writes the paid days, and where none
 * is, the chapter records them, so they are never written twice. A member who was a member when the walk
 * began pays the term that held that day as the walk begins; one who joins pays as they join.
 *
 * A member in grace has the term that began a few days ago invoiced and not paid. A lapsed one stopped
 * paying at a week of the year: that term and the next are invoiced and not paid, and nothing after.
 * Beside the dues: a seat for each class a person took, five of them with half waived; fifteen payments
 * recorded as cash or by check; and three people in credit.
 *
 * A later load brings each paying member in good standing up to today: each term from the day after
 * their last paid day, invoiced and paid at the real now. A member in grace whose grace ran out since an
 * earlier load is brought back into grace as on the first load, where the size says so: on the day their unpaid term would have
 * begun, the term left unpaid is voided, the days from their last paid day to that day are invoiced and
 * paid, and a new term from that day is invoiced and left unpaid.
 */
final readonly class MoneySamples implements SampleChapter
{
    /** The plugin the set's payments are taken through: the development machine's own. */
    private const string PLUGIN = 'SamplePayments';

    /** How many payments are recorded as cash or by check in the whole set, and in the small one. */
    private const array OUTSIDE = [true => 15, false => 2];

    /** How many class seats have half waived. */
    private const int WAIVED = 5;

    /**
     * @param  Ledger  $ledger  Writes the invoices and payments.
     * @param  LedgerReader  $reader  Their lines and what is owed.
     * @param  PaidLineHandlers  $handlers  Whether paying a term writes its paid days.
     * @param  MembershipRepository  $memberships  Records the paid days.
     * @param  MembershipStatuses  $statuses  A member's membership and last paid day, for a later load.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  ClockInterface  $clock  The moment of each act, as the walk has moved it.
     */
    public function __construct(
        private Ledger $ledger,
        private LedgerReader $reader,
        private PaidLineHandlers $handlers,
        private MembershipRepository $memberships,
        private MembershipStatuses $statuses,
        private SettingsReader $settings,
        private ClockInterface $clock,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'money';
    }

    /**
     * What the chapter holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'invoices';
    }

    /**
     * Nothing is made at the start: every invoice is an act of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * The dues, the class seats and the credits of the people this load makes.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        $actions = [];
        $outside = new \ArrayObject(['left' => self::OUTSIDE[$context->size->whole], 'waived' => self::WAIVED]);
        foreach (SampleRoster::of($context->size) as $sample) {
            if (! isset($context->newPeople[$sample->number])) {
                continue;
            }
            if ($sample->pays()) {
                array_push($actions, ...$this->dues($context, $sample, $outside));
            }
            if (isset($context->sessionsTaken[$sample->number])) {
                $actions[] = $this->seat($context, $sample, $context->sessionsTaken[$sample->number], $outside);
            }
            if ($sample->inCredit) {
                $joined = $context->at($sample->joins);
                $at = max($context->at(0.8), $joined->modify('+1 day'));
                $actions[] = new SampleAction($at > $context->now ? $context->now : $at, $this->key(), function () use ($context, $sample): int {
                    self::accepted($this->ledger->giveCredit($context->people[$sample->number], $this->money(SampleSetWords::CREDIT), SampleSetWords::REASONS['credit']));

                    return 0;
                });
            }
        }
        array_push($actions, ...$this->backInGrace($context));

        return $actions;
    }

    /**
     * The acts that bring each member in grace whose grace ran out since an earlier load back into grace,
     * each on the day their unpaid term begins again, as many days before today as on a first load.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    private function backInGrace(SampleContext $context): array
    {
        if (! $context->size->bringsBackGrace) {
            return [];
        }
        $plans = [];
        foreach ($context->plans as $plan) {
            $plans[$plan->id] = $plan;
        }
        $actions = [];
        foreach (SampleRoster::of($context->size) as $sample) {
            $person = $context->people[$sample->number] ?? null;
            if ($person === null || isset($context->newPeople[$sample->number]) || ! $sample->pays() || $sample->standing !== SamplePerson::GRACE) {
                continue;
            }
            $status = $this->statuses->getStatusAt($person, $context->now);
            $membership = $status->membership;
            if ($status->status !== MembershipStatus::Lapsed || $membership === null || ! isset($plans[$membership->plan_id])) {
                continue;
            }
            $plan = $plans[$membership->plan_id];
            $start = CarbonImmutable::parse($context->today())->subDays($sample->phase)->format('Y-m-d');
            $actions[] = new SampleAction($context->morningOf($start), $this->key(), function () use ($context, $person, $membership, $plan, $start): int {
                $invoiceKeys = array_values(array_unique(array_map(static fn (InvoiceLine $line): int => $line->invoice_id, $this->reader->openLinesFor(InvoiceLineType::MembershipTerm, $membership->public_id))));
                foreach ((new Invoice)->newQuery()->whereIn('id', $invoiceKeys)->orderBy('id')->get() as $invoice) {
                    self::accepted($this->ledger->voidWhole($invoice, SampleSetWords::REASONS['termReplaced'], $context->admin()));
                }
                $through = $this->statuses->getDetailsByMembership([$membership])[$membership->id]->paidThrough();
                $made = 1;
                if ($through !== null && $through < CarbonImmutable::parse($start)->subDay()->format('Y-m-d')) {
                    $this->term($context, $person, $membership, $plan, self::dayAfter($through), CarbonImmutable::parse($start)->subDay()->format('Y-m-d'), LedgerInvoiceType::Renewal, true, null);
                    $made++;
                }
                $this->term($context, $person, $membership, $plan, $start, self::termEnd($start, $plan->term), LedgerInvoiceType::Renewal, false, null);

                return $made;
            });
        }

        return $actions;
    }

    /**
     * Bring each paying member in good standing up to today.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $plans = [];
        foreach ($context->plans as $plan) {
            $plans[$plan->id] = $plan;
        }
        $made = 0;
        foreach (SampleRoster::of($context->size) as $sample) {
            $person = $context->people[$sample->number] ?? null;
            if ($person === null || isset($context->newPeople[$sample->number]) || ! $sample->pays() || $sample->standing !== SamplePerson::GOOD) {
                continue;
            }
            $status = $this->statuses->getStatusAt($person, $context->now);
            $membership = $status->membership;
            if ($membership === null || ! in_array($status->status, [MembershipStatus::Good, MembershipStatus::Grace], true) || ! isset($plans[$membership->plan_id])) {
                continue;
            }
            $plan = $plans[$membership->plan_id];
            $through = $this->statuses->getDetailsByMembership([$membership])[$membership->id]->paidThrough();
            while ($through !== null && $through < $context->today()) {
                $start = self::dayAfter($through);
                $end = self::termEnd($start, $plan->term);
                $this->term($context, $person, $membership, $plan, $start, $end, LedgerInvoiceType::Renewal, true, null);
                $made++;
                $through = $end;
            }
        }

        return $made;
    }

    /**
     * The acts of one member's dues through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @param  SamplePerson  $sample  The member, who pays.
     * @param  \ArrayObject<string, int>  $outside  How many more payments are cash or check, and seats waived.
     * @return list<SampleAction>
     */
    private function dues(SampleContext $context, SamplePerson $sample, \ArrayObject $outside): array
    {
        $plan = $context->plans[(string) $sample->planKey] ?? null;
        if ($plan === null) {
            return [];
        }
        $today = $context->today();
        $joined = $context->at($sample->joins);
        $phase = CarbonImmutable::parse($today, $context->zone)->subDays($sample->phase)->format('Y-m-d');
        // Every term begins a whole number of terms from one day, the day they joined or the day their
        // term begins this month, so a term that begins on the 31st never slips to the 30th by a short
        // month on the way and a member in grace has their unpaid term begin on that day.
        $anchor = $sample->joins > 0.0 ? $context->dayOf($joined) : $phase;
        $back = 0;
        while ($sample->joins <= 0.0 && self::termStart($anchor, $plan->term, -$back) > $context->dayOf($context->walkStart)) {
            $back++;
        }
        $boundaries = [];
        for ($terms = -$back; ($day = self::termStart($anchor, $plan->term, $terms)) <= $today; $terms++) {
            $boundaries[] = $day;
        }
        $stop = null;
        if ($sample->standing === SamplePerson::LAPSED) {
            // A lapsed member stops paying at the first term to begin on or after a day of the walk, and
            // never at one so late that their grace has not run out today: then at the last that is not.
            $from = $context->dayOf($context->at(0.15 + 0.06 * ($sample->number % 5)));
            $latest = CarbonImmutable::parse($today)->subDays(SampleSetWords::GRACE_DAYS + 1)->format('Y-m-d');
            foreach ($boundaries as $place => $day) {
                if ($place > 0 && $day <= $latest) {
                    $stop = $day;
                    if ($day >= $from) {
                        break;
                    }
                }
            }
        }
        $actions = [];
        $unpaid = 0;
        foreach ($boundaries as $place => $day) {
            $at = $place === 0 ? $joined->modify('+1 minute') : $context->morningOf($day);
            $pay = true;
            if ($sample->standing === SamplePerson::GRACE && $day >= $phase) {
                $pay = false;
            }
            if ($stop !== null && $day >= $stop) {
                if ($unpaid >= 2) {
                    break;
                }
                $pay = false;
                $unpaid++;
            }
            $end = CarbonImmutable::parse(self::termStart($anchor, $plan->term, $place - $back + 1))->subDay()->format('Y-m-d');
            $type = $place === 0 && $sample->joins > 0.0 ? LedgerInvoiceType::Joining : LedgerInvoiceType::Renewal;
            $actions[] = new SampleAction($at, $this->key(), function () use ($context, $sample, $plan, $day, $end, $type, $pay, $outside): int {
                $byHand = $pay && $plan->term === PlanTerm::Yearly && $outside['left'] > 0;
                if ($byHand) {
                    $outside['left']--;
                }
                $this->term($context, $context->people[$sample->number], $context->memberships[$sample->number], $plan, $day, $end, $type, $pay, $byHand ? ($outside['left'] % 2 === 0 ? LedgerExternalMethod::Check : LedgerExternalMethod::Cash) : null);

                return 1;
            });
        }

        return $actions;
    }

    /**
     * Invoice one term, and pay it where it is paid, recording its paid days where no handler does.
     *
     * @param  SampleContext  $context  The load.
     * @param  Person  $payer  Who pays.
     * @param  Membership  $membership  The membership.
     * @param  Plan  $plan  Its plan.
     * @param  string  $start  The term's first day, `Y-m-d`.
     * @param  string  $end  Its last day, `Y-m-d`.
     * @param  LedgerInvoiceType  $type  A joining or a renewal.
     * @param  bool  $pay  Whether it is paid.
     * @param  ?LedgerExternalMethod  $byHand  How it was paid at the front desk; null for through the plugin.
     */
    private function term(SampleContext $context, Person $payer, Membership $membership, Plan $plan, string $start, string $end, LedgerInvoiceType $type, bool $pay, ?LedgerExternalMethod $byHand): void
    {
        $words = sprintf(SampleSetWords::REASONS['term'], $plan->name, $start, $end);
        $invoice = self::accepted($this->ledger->raise(new NewInvoice(
            $payer,
            $type,
            [new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, $words, $plan->price(), new LineTerm($start, $end)))],
            $start,
        )));
        if (! $pay) {
            return;
        }
        $this->pay($context, $invoice, $byHand);
        if ($this->handlers->of(InvoiceLineType::MembershipTerm) === null) {
            self::accepted($this->memberships->recordPeriod($membership, $start, $end, MembershipWriter::Payment));
        }
    }

    /**
     * The act of a class seat: invoiced three days before the class, to the person or their guardian,
     * at the price they pay, half waived for the first few, and paid.
     *
     * @param  SampleContext  $context  The load.
     * @param  SamplePerson  $sample  Who took it.
     * @param  string  $class  The class: `row:step`.
     * @param  \ArrayObject<string, int>  $outside  How many more seats are waived.
     */
    private function seat(SampleContext $context, SamplePerson $sample, string $class, \ArrayObject $outside): SampleAction
    {
        return new SampleAction(SampleSessions::invoicedAt($context, $class), $this->key(), function () use ($context, $sample, $class, $outside): int {
            $session = $context->sessions[$class] ?? null;
            $row = SampleSetWords::SESSIONS[explode(':', $class)[0]];
            $program = SampleSetWords::PROGRAMS[$row['program'] ?? throw new \LogicException("The class {$class} is of no program, so it has no price.")];
            $price = $sample->isCovered() ? $program[2] : (int) $program[3];
            if ($session === null || $price <= 0) {
                return 0;
            }
            $payer = $sample->guardian !== null ? $context->people[$sample->guardian] : $context->people[$sample->number];
            $invoice = self::accepted($this->ledger->raise(new NewInvoice(
                $payer,
                LedgerInvoiceType::ByHand,
                [new PricedLine(new DueItem(InvoiceLineType::ClassSeat, $session->public_id, sprintf(SampleSetWords::REASONS['classSeat'], $row['title']), $this->money($price)))],
                $this->today($context),
            )));
            if ($outside['waived'] > 0) {
                $outside['waived']--;
                self::accepted($this->ledger->adjust($invoice, $this->lines($invoice)[0], LedgerAdjustmentType::Waive, intdiv($price, 2), SampleSetWords::REASONS['waived'], ActedBy::person($context->admin())));
            }
            $this->pay($context, $invoice, null);

            return 1;
        });
    }

    /**
     * Pay what is owed on an invoice now: through the plugin, or at the front desk.
     *
     * @param  SampleContext  $context  The load.
     * @param  Invoice  $invoice  The invoice.
     * @param  ?LedgerExternalMethod  $byHand  How it was paid at the front desk; null for through the plugin.
     */
    private function pay(SampleContext $context, Invoice $invoice, ?LedgerExternalMethod $byHand): void
    {
        $view = $this->reader->view($invoice);
        $owed = $view->owed();
        if ($owed <= 0) {
            return;
        }
        $day = $this->today($context);
        if ($byHand !== null) {
            self::accepted($this->ledger->recordExternalPayment($invoice, $this->money($owed), $byHand, $day, SampleSetWords::REASONS['cash'], ActedBy::person($context->admin())));

            return;
        }
        self::accepted($this->ledger->recordPayment(new NewPayment(
            $view->payer,
            $this->money($owed),
            LedgerPaymentMethod::Plugin,
            'sample.'.$invoice->public_id,
            $day,
            $this->lines($invoice),
            pluginId: self::PLUGIN,
        )));
    }

    /**
     * The day it is now where the organization is, as the walk has moved the clock.
     *
     * @param  SampleContext  $context  The load.
     */
    private function today(SampleContext $context): string
    {
        return $context->dayOf($this->clock->now());
    }

    /**
     * The lines of an invoice that charge something.
     *
     * @param  Invoice  $invoice  The invoice.
     * @return list<InvoiceLine>
     */
    private function lines(Invoice $invoice): array
    {
        return array_values(array_filter($this->reader->linesOf($invoice), static fn (InvoiceLine $line): bool => $line->amount > 0));
    }

    /**
     * An amount in the organization's currency.
     *
     * @param  int  $amount  Minor units.
     */
    private function money(int $amount): Money
    {
        return new Money($amount, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY));
    }

    /**
     * The first day of a term some terms from another's first day.
     *
     * @param  string  $day  A term's first day, `Y-m-d`.
     * @param  PlanTerm  $term  The term.
     * @param  int  $terms  How many terms on: below nothing for back.
     */
    private static function termStart(string $day, PlanTerm $term, int $terms): string
    {
        $date = CarbonImmutable::parse($day);

        return ($term === PlanTerm::Yearly ? $date->addYearsNoOverflow($terms) : $date->addMonthsNoOverflow($terms))->format('Y-m-d');
    }

    /**
     * The last day of a term that begins on a day.
     *
     * @param  string  $start  Its first day, `Y-m-d`.
     * @param  PlanTerm  $term  The term.
     */
    private static function termEnd(string $start, PlanTerm $term): string
    {
        return CarbonImmutable::parse(self::termStart($start, $term, 1))->subDay()->format('Y-m-d');
    }

    /**
     * The day after a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    private static function dayAfter(string $day): string
    {
        return CarbonImmutable::parse($day)->addDay()->format('Y-m-d');
    }

    /**
     * What the ledger or the memberships answered, where they did not refuse.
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
            throw new \LogicException("A sample of money was refused: {$result->devMessage}");
        }

        return $result;
    }
}
