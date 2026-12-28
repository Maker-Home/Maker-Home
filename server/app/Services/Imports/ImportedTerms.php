<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\HouseholdRepository;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportStepPlace;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PluginReferenceType;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PeriodSource;
use App\Enums\Memberships\PlanTerm;
use App\Models\Integrations\PluginRecord;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Integrations\GuardedPaymentPlugin;
use App\Services\Integrations\PluginRegistry;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipPlans;
use App\Support\Billing\BillingDay;
use App\Support\Imports\ImportedMembership;
use App\Support\Imports\ImportedMoneyFigures;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportOutlines;
use App\Support\Imports\ImportTally;
use App\Support\Imports\ImportTimeLimit;
use App\Support\Imports\LineDetails;
use App\Support\Imports\RecordRefused;
use App\Support\Imports\RunOutOfTime;
use App\Support\Memberships\MembershipDetails;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Rebuilds a membership's past terms from the source's paid membership invoices, or from the payment company's record of a legacy subscription's payments (MIG-2, MEM-17, MIG-37).
 *
 * It runs after the money of a run is placed, for each membership the source bills whose record in force
 * gives a last paid day and no first day. Each term is a paid span marked by what worked it out, written
 * once through the memberships part's writer as the import and corrected, never edited; standing reads it
 * whatever marked it. An invoice counts where the import brought it for the payer, of type joining or
 * renewal, with one membership term line of one term's amount, nothing owed and not voided. Each term is
 * one plan term long, counted as the billing day is (PAY-33): the newest ends on the last paid day, an
 * earlier one ends the day before the next begins where its day is within two terms of that beginning,
 * since the source dates a renewal invoice ahead of its term, and otherwise runs one term from its own
 * day, the days between claimed by nobody. Every first day is counted back in whole terms from an anchor
 * and never from the term beside it, and a renewal day of the 29th to the 31st is counted by the day of
 * the month the terms recorded before fall on, so a later run derives the same days. An invoice that gives
 * no term is listed by its payer with why. A term recorded before with the same first day is left, one
 * that reads later than derived is corrected down, and one whose first day is not derived now is left and
 * listed. The company's record is read once a whole run, before anything is placed, for the last
 * {@see PROVIDER_MONTHS} months, from each payment plugin in use with a subscription on record; a plugin
 * that cannot answer has its subscriptions listed, and of each payment only its day and the company's id
 * are held, for the run.
 */
final readonly class ImportedTerms
{
    /** The comparison's line of the terms worked out from invoices: the invoices counted at the source, the terms here. */
    public const string INVOICE_TERMS = 'membership terms from invoices';

    /** The comparison's line of the records whose last paid day is not within two terms after their last paid invoice's day. */
    public const string INVOICES_APART = 'records whose last paid day is not within two terms after their last paid invoice';

    /** The comparison's line of the terms worked out from the payment company's record: its payments, the terms here. */
    public const string PROVIDER_TERMS = 'membership terms from the payment company\'s record';

    /** The comparison's line of the subscriptions whose last paid day is not within two intervals after their last payment. */
    public const string PROVIDER_APART = 'subscriptions whose last paid day is not within two intervals after their last payment';

    /** How many months back the payment company's record is read. */
    public const int PROVIDER_MONTHS = 36;

    /** How many days one read of the payment company's record spans, within the 31 a company may allow. */
    public const int PERIOD_DAYS = 30;

    /** The most pages read of one period, past which the plugin's read is taken as refused. */
    public const int MOST_PAGES = 100;

    /** How many terms before the next term an earlier one's day may be and still end the day before it. */
    private const int CHAIN_TERMS = 2;

    /** Why an invoice paid in part gives no term. */
    private const string PAID_IN_PART = 'It is paid in part, so it gives no term.';

    /** Why an invoice not paid gives no term. */
    private const string NOT_PAID = 'It is not paid, so it gives no term.';

    /** Why an invoice whose term is not one of its plan's gives no term. */
    private const string NOT_ONE_TERM = 'Its membership term is not one term of the plan, so it gives no term.';

    /**
     * @param  ConnectionResolverInterface  $connections  Each membership's transaction. Its default connection is asked at each call.
     * @param  MembershipRepository  $memberships  Records and corrects the terms, and reads each as its latest correction says.
     * @param  HouseholdRepository  $households  Who pays for a household's membership.
     * @param  MembershipPlans  $plans  The plan each membership is on now.
     * @param  ImportLinks  $links  The membership and the person each record leads to.
     * @param  LedgerReader  $reader  The invoices' lines and what is owed of them.
     * @param  PluginRegistry  $registry  The payment plugins in use.
     * @param  MembershipDays  $days  Now, and the day of a moment.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private MembershipRepository $memberships,
        private HouseholdRepository $households,
        private MembershipPlans $plans,
        private ImportLinks $links,
        private LedgerReader $reader,
        private PluginRegistry $registry,
        private MembershipDays $days,
    ) {}

    /**
     * Read the payment company's record of the legacy subscriptions' payments, for a whole run: for each
     * payment plugin in use that has a subscription on record with the company's id, the payments of the
     * last {@see PROVIDER_MONTHS} months by the subscription's id at the company, each payment's id with its
     * day; or why they could not be read.
     *
     * @param  ImportTimeLimit  $time  The run's time limit, checked before each call.
     * @return array<int, array<string, array<string, string>>|string> By the plugin's row key: the days of
     *                                                                 the payments, by the company's id
     *                                                                 for each, by the subscription's id;
     *                                                                 or why none could be read.
     *
     * @throws RunOutOfTime When the run comes near its time limit.
     */
    public function readProviderPayments(ImportTimeLimit $time): array
    {
        $read = [];
        foreach ($this->registry->ofCapability(Capability::PaymentInterface) as $plugin) {
            $key = $plugin->recordId;
            if ($key === null || ! LegacySubscription::query()->where('plugin_id', $key)->whereNotNull('provider_reference')->whereNull('ended_at')->exists()) {
                continue;
            }
            if (! $plugin->can(PaymentAbility::ReadsSubscriptionPayments)) {
                $read[$key] = 'its payment plugin cannot read the payments the payment company took.';

                continue;
            }
            $handed = $this->registry->paymentPlugin($plugin);
            $read[$key] = $handed instanceof GuardedPaymentPlugin ? $this->readPlugin($handed, $time) : 'the payment company could not be read: '.$handed->message;
        }

        return $read;
    }

    /**
     * Rebuild the past terms of the memberships a run placed, and answer the comparison's lines of them for
     * a whole run.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<ImportedRecord>  $records  The records of memberships the run read.
     * @param  ImportedMoneyFigures  $money  What the run read of the money, with the invoices the source voided.
     * @param  ?ImportOutlines  $outlines  The outlines a run read, which say whose invoices wait for a full read:
     *                                     for an incremental run, every payer whose documents it did not read
     *                                     whole, whose terms stand as they are (MIG-6); null where every invoice
     *                                     of the payers read was.
     * @param  ?array<int, array<string, array<string, string>>|string>  $providerPayments  The payment company's record,
     *                                                                                      as {@see readProviderPayments()}
     *                                                                                      gives it; null when not read,
     *                                                                                      as for a refresh of one person.
     * @param  bool  $wholeRun  Whether the run read the whole source, not one person.
     * @param  ImportTally  $tally  What the run has done.
     * @param  string  $sourceName  The source's name, which a step done there names.
     * @return list<array{measure: string, source: int, here: int}> The comparison's lines; none for a refresh.
     */
    public function placeAll(int $pluginId, array $records, ImportedMoneyFigures $money, ?ImportOutlines $outlines, ?array $providerPayments, bool $wholeRun, ImportTally $tally, string $sourceName): array
    {
        $source = PluginRecord::query()->whereKey($pluginId)->value('public_id');
        if (! is_string($source)) {
            return [];
        }
        $waiting = $this->waitingPayers($outlines);
        $figures = ['invoices' => 0, 'invoiceTerms' => 0, 'invoicesApart' => 0, 'payments' => 0, 'companyTerms' => 0, 'companyApart' => 0];
        $done = [];
        foreach ($records as $record) {
            $imported = ImportedMembership::from($record);
            if (is_string($imported) || ! $imported->inForce || $imported->startsOn !== null || $imported->paidThrough === null) {
                continue;
            }
            $placed = $this->placed($pluginId, $imported);
            if ($placed === null || isset($done[$placed[0]->id])) {
                continue;
            }
            [$membership, $payer] = $placed;
            $done[$membership->id] = true;
            $plan = $this->plans->now($membership);
            $subscription = LegacySubscription::query()->where('membership_id', $membership->id)->whereNotNull('provider_reference')->whereNull('ended_at')->orderByDesc('id')->first();
            if ($subscription !== null) {
                if ($providerPayments !== null) {
                    $this->fromProvider($membership, $payer, $plan, $imported, $subscription, $providerPayments, $tally, $figures);
                }

                continue;
            }
            if ($money->readsInvoices && ! ($outlines?->payerWaits($imported->personReference, $waiting) ?? false)) {
                $this->fromInvoices($source, $sourceName, $membership, $payer, $plan, $imported, $money, $tally, $figures);
            }
        }
        if (! $wholeRun) {
            return [];
        }
        $rows = [];
        if ($money->readsInvoices) {
            $rows[] = ['measure' => self::INVOICE_TERMS, 'source' => $figures['invoices'], 'here' => $figures['invoiceTerms']];
            $rows[] = ['measure' => self::INVOICES_APART, 'source' => $figures['invoicesApart'], 'here' => 0];
        }
        if ($providerPayments !== null && $providerPayments !== []) {
            $rows[] = ['measure' => self::PROVIDER_TERMS, 'source' => $figures['payments'], 'here' => $figures['companyTerms']];
            $rows[] = ['measure' => self::PROVIDER_APART, 'source' => $figures['companyApart'], 'here' => 0];
        }

        return $rows;
    }

    /**
     * Read one plugin's record of subscription payments, the periods the oldest first and each a page at a
     * time.
     *
     * @param  GuardedPaymentPlugin  $handed  The plugin, as the registry hands it.
     * @param  ImportTimeLimit  $time  The run's time limit.
     * @return array<string, array<string, string>>|string The days of the payments, by the company's id for each, by the subscription's id; or why none could be read.
     *
     * @throws RunOutOfTime When the run comes near its time limit.
     */
    private function readPlugin(GuardedPaymentPlugin $handed, ImportTimeLimit $time): array|string
    {
        $until = $this->days->now();
        $from = $until->modify('-'.self::PROVIDER_MONTHS.' months');
        $payments = [];
        for ($start = $from; $start < $until; $start = $end) {
            $end = $start->modify('+'.self::PERIOD_DAYS.' days');
            $end = $end > $until ? $until : $end;
            $cursor = null;
            for ($pages = 0; ; $pages++) {
                if ($pages === self::MOST_PAGES) {
                    return 'the payment company answered more pages than one read takes.';
                }
                $time->stopIfNearlyUp(ImportType::Memberships);
                $page = $handed->listSubscriptionPayments(new PaymentPeriodRequest($start, $end, new PaymentPageRequest($cursor, PaymentPageRequest::MAXIMUM_LIMIT)));
                if ($page instanceof Refusal) {
                    return 'the payment company could not be read: '.$page->message;
                }
                foreach ($page->payments as $payment) {
                    $payments[$payment->subscriptionKey][$payment->paymentReference] ??= $this->days->dayOf($payment->at);
                }
                if ($page->nextCursor === null) {
                    break;
                }
                $cursor = $page->nextCursor;
            }
        }

        return $payments;
    }

    /**
     * The source's ids of the payers with an invoice that waits for a full read, whose invoices this run
     * did not read whole.
     *
     * @param  ?ImportOutlines  $outlines  The outlines; null where none were read.
     * @return array<string, true>
     */
    private function waitingPayers(?ImportOutlines $outlines): array
    {
        $waiting = [];
        if ($outlines === null) {
            return $waiting;
        }
        foreach ($outlines->invoices as $outline) {
            $payer = ImportFields::text($outline->fields, ImportFields::PERSON_REFERENCE);
            if ($payer !== null && $outlines->waits(ImportType::Invoices, $outline->externalId)) {
                $waiting[$payer] = true;
            }
        }

        return $waiting;
    }

    /**
     * The membership a record writes and the person who pays for it: the membership its link leads to,
     * which the source bills, where the record's person is the one whose record writes it, as a household's
     * is only its payer's; null otherwise.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportedMembership  $imported  The record.
     * @return ?array{0: Membership, 1: Person}
     */
    private function placed(int $pluginId, ImportedMembership $imported): ?array
    {
        $link = $this->links->find($pluginId, ImportLinkType::Membership, $imported->externalId);
        $membership = $link === null ? null : Membership::query()->whereKey($link->localId())->first();
        $personLink = $this->links->find($pluginId, ImportLinkType::Person, $imported->personReference);
        $person = $personLink === null ? null : Person::query()->whereKey($personLink->localId())->first();
        if ($membership === null || $person === null || ! $membership->isInChargeElsewhere()) {
            return null;
        }
        $household = $membership->household_id === null ? null : Household::query()->whereKey($membership->household_id)->first();
        $writer = $household === null ? $membership->person_id : $this->households->getPayer($household)->id;

        return $writer === $person->id ? [$membership, $person] : null;
    }

    /**
     * Rebuild a membership's terms from its payer's invoices, listing each that gives none.
     *
     * @param  string  $source  The public id of the source's plugin record.
     * @param  string  $sourceName  The source's name.
     * @param  Membership  $membership  The membership.
     * @param  Person  $payer  Who pays for it.
     * @param  Plan  $plan  Its plan now.
     * @param  ImportedMembership  $imported  The record that writes it.
     * @param  ImportedMoneyFigures  $money  What the run read of the money.
     * @param  ImportTally  $tally  What the run has done.
     * @param  array<string, int>  $figures  The comparison's counts; added to.
     */
    private function fromInvoices(string $source, string $sourceName, Membership $membership, Person $payer, Plan $plan, ImportedMembership $imported, ImportedMoneyFigures $money, ImportTally $tally, array &$figures): void
    {
        $prefix = MoneyImport::invoiceKey($source, '');
        $voided = array_fill_keys($money->voidedInvoices, true);
        $dated = [];
        $invoices = Invoice::query()->where('payer_person_id', $payer->id)->where('brought_by_import', true)
            ->where('origin_key', 'like', addcslashes($prefix, '\\%_').'%')
            ->whereIn('type', [LedgerInvoiceType::Joining->value, LedgerInvoiceType::Renewal->value])->orderBy('id')->get();
        $byReference = [];
        $line = static fn (Invoice $invoice, string $step, ?ImportStepPlace $stepAt): LineDetails => new LineDetails(null, $invoice->raised_at->toDateTimeImmutable(), PluginReferenceType::Invoice, $invoice->id, $step, $stepAt);
        foreach ($invoices as $invoice) {
            $byReference[substr((string) $invoice->origin_key, strlen($prefix))] = $invoice;
            $lines = $this->reader->linesOf($invoice);
            $terms = array_values(array_filter($lines, static fn (InvoiceLine $line): bool => $line->type === InvoiceLineType::MembershipTerm));
            if (count($terms) !== 1) {
                continue;
            }
            $figures['invoices']++;
            $reference = substr((string) $invoice->origin_key, strlen($prefix));
            $why = $this->whyNoTerm($terms[0], $lines, $plan, isset($voided[$reference]));
            if ($why !== null) {
                [$step, $stepAt] = match ($why) {
                    self::PAID_IN_PART => ['Nothing until it is paid in full', null],
                    self::NOT_PAID => ['Nothing until it is paid', null],
                    self::NOT_ONE_TERM => ["Correct the plan's term here, or the invoice at {$sourceName}", ImportStepPlace::Here],
                    default => [SessionImport::NOTHING_TO_DO, null],
                };
                $tally->difference(ImportType::Invoices->value, $reference, $why, $payer->id, $line($invoice, $step, $stepAt));

                continue;
            }
            $dated[] = ['day' => $this->days->dayOf($invoice->raised_at), 'reference' => $reference];
        }
        $derived = self::derive($dated, (string) $imported->paidThrough, self::months($plan->term), $this->dayOfMonth($membership, PeriodSource::Invoices, (string) $imported->paidThrough));
        foreach ($derived['after'] as $reference) {
            $tally->difference(ImportType::Invoices->value, $reference, 'It is dated after the last paid day the source gives, so it gives no term.', $payer->id, isset($byReference[$reference]) ? $line($byReference[$reference], SessionImport::NOTHING_TO_DO, null) : null);
        }
        foreach ($derived['overlaps'] as $reference) {
            $tally->difference(ImportType::Invoices->value, $reference, 'It is dated inside a term placed already, so it gives no term of its own.', $payer->id, isset($byReference[$reference]) ? $line($byReference[$reference], SessionImport::NOTHING_TO_DO, null) : null);
        }
        if ($derived['apart']) {
            $figures['invoicesApart']++;
        }
        $this->write($membership, $derived['terms'], (string) $imported->paidThrough, PeriodSource::Invoices, $imported, $payer, $tally);
        $figures['invoiceTerms'] += MembershipPeriod::query()->where('membership_id', $membership->id)->where('recorded_by', PeriodSource::Invoices->value)->count();
    }

    /**
     * Why a joining or renewal invoice with one membership term line gives no term; null where it gives one.
     *
     * @param  InvoiceLine  $term  Its membership term line.
     * @param  list<InvoiceLine>  $lines  All its lines.
     * @param  Plan  $plan  The plan of the membership it would be placed on.
     * @param  bool  $voidedAtSource  Whether the source voided it.
     */
    private function whyNoTerm(InvoiceLine $term, array $lines, Plan $plan, bool $voidedAtSource): ?string
    {
        $figures = $this->reader->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));
        if ($voidedAtSource || ($figures[$term->id] ?? null)?->void === true) {
            return 'It was voided, so it gives no term.';
        }
        $owed = 0;
        $paid = 0;
        foreach ($figures as $line) {
            $owed += $line->owed();
            $paid += $line->paid;
        }
        if ($owed > 0) {
            return $paid > 0 ? self::PAID_IN_PART : self::NOT_PAID;
        }
        if ($term->amount !== $plan->price_amount) {
            return self::NOT_ONE_TERM;
        }

        return null;
    }

    /**
     * Rebuild a legacy subscriber's terms from the payment company's record of their subscription's
     * payments, or list the subscription where the record could not be read.
     *
     * @param  Membership  $membership  The membership.
     * @param  Person  $payer  Who pays for it.
     * @param  Plan  $plan  Its plan now.
     * @param  ImportedMembership  $imported  The record that writes it.
     * @param  LegacySubscription  $subscription  The subscription on record that pays for it, with the company's id.
     * @param  array<int, array<string, array<string, string>>|string>  $providerPayments  The payment company's record.
     * @param  ImportTally  $tally  What the run has done.
     * @param  array<string, int>  $figures  The comparison's counts; added to.
     */
    private function fromProvider(Membership $membership, Person $payer, Plan $plan, ImportedMembership $imported, LegacySubscription $subscription, array $providerPayments, ImportTally $tally, array &$figures): void
    {
        $key = (string) $subscription->provider_reference;
        $read = $providerPayments[$subscription->plugin_id] ?? null;
        if ($read === null) {
            if ($this->inUse($subscription->plugin_id)) {
                // Recorded by this run, after the record was read: the next whole run reads it.
                return;
            }
            $read = 'its payment plugin is not in use.';
        }
        if (is_string($read)) {
            $tally->unplaced(ImportTally::LEGACY_SUBSCRIPTION_TYPE, $key, 'Its terms are not worked out from the payment company\'s record: '.$read, false, $payer->id, new LineDetails(step: "Correct the subscription on the person's page", stepAt: ImportStepPlace::Here));

            return;
        }
        $dated = [];
        foreach ($read[$key] ?? [] as $reference => $day) {
            $dated[] = ['day' => $day, 'reference' => (string) $reference];
        }
        if ($dated === []) {
            // The terms recorded before are left as they are: nothing the company says moves them.
            $tally->unplaced(ImportTally::LEGACY_SUBSCRIPTION_TYPE, $key, 'Its terms are not worked out from the payment company\'s record: there are no payments of it in the company\'s record.', false, $payer->id, new LineDetails(step: "Correct the subscription on the person's page", stepAt: ImportStepPlace::Here));

            return;
        }
        $figures['payments'] += count($dated);
        $derived = self::derive($dated, (string) $imported->paidThrough, $subscription->interval_months ?? self::months($plan->term), $this->dayOfMonth($membership, PeriodSource::ProviderPayments, (string) $imported->paidThrough));
        $outside = count($derived['after']) + count($derived['overlaps']);
        if ($outside > 0) {
            $tally->difference(ImportTally::LEGACY_SUBSCRIPTION_TYPE, $key, $outside.' of its payments at the payment company fall after the last paid day or inside a term placed already, so they give no term of their own.', $payer->id, new LineDetails(step: SessionImport::NOTHING_TO_DO));
        }
        if ($derived['apart']) {
            $figures['companyApart']++;
        }
        $this->write($membership, $derived['terms'], (string) $imported->paidThrough, PeriodSource::ProviderPayments, $imported, $payer, $tally);
        $figures['companyTerms'] += MembershipPeriod::query()->where('membership_id', $membership->id)->where('recorded_by', PeriodSource::ProviderPayments->value)->count();
    }

    /**
     * The terms some dated documents give, newest first, as the class says: each term's first and last day;
     * the references of those dated after the last paid day; those of the ones dated inside a term placed
     * already; and whether the newest that counts is not within two terms before the day after the last
     * paid day, so it does not end on it. The day after the last paid day is counted back by the billing
     * day of the month given (PAY-33), so a renewal day of the 31st is the 30th of April and the 28th of
     * February, and its own day where none is given.
     *
     * @param  list<array{day: string, reference: string}>  $dated  The documents that count, each with its day, `Y-m-d`.
     * @param  string  $paidThrough  The record's last paid day, `Y-m-d`.
     * @param  int  $months  How many months one term is, above nothing.
     * @param  ?int  $dayOfMonth  The billing day of the month the day after the last paid day falls on, 1 to 31; null for that day's own.
     * @return array{terms: list<array{0: string, 1: string}>, after: list<string>, overlaps: list<string>, apart: bool}
     */
    public static function derive(array $dated, string $paidThrough, int $months, ?int $dayOfMonth = null): array
    {
        usort($dated, static fn (array $one, array $other): int => [$other['day'], $other['reference']] <=> [$one['day'], $one['reference']]);
        $anchor = MembershipDetails::addDays($paidThrough, 1);
        $billing = $dayOfMonth === null ? new BillingDay($anchor) : self::billingDay($anchor, $dayOfMonth);
        $back = 0;
        $next = $anchor;
        $terms = [];
        $after = [];
        $overlaps = [];
        $apart = false;
        foreach ($dated as ['day' => $day, 'reference' => $reference]) {
            if ($day > $paidThrough) {
                $after[] = $reference;

                continue;
            }
            if ($day >= $next) {
                $overlaps[] = $reference;

                continue;
            }
            if ($day >= $billing->monthsAfter($anchor, -($back + self::CHAIN_TERMS) * $months)) {
                $starts = $billing->monthsAfter($anchor, -($back + 1) * $months);
                $terms[] = [$starts, MembershipDetails::addDays($next, -1)];
                $back++;
                $next = $starts;

                continue;
            }
            if ($terms === []) {
                $apart = true;
            }
            $anchor = $day;
            $billing = new BillingDay($day);
            $back = 0;
            $next = $day;
            $terms[] = [$day, MembershipDetails::addDays($billing->monthsAfter($day, $months), -1)];
        }

        return ['terms' => $terms, 'after' => $after, 'overlaps' => $overlaps, 'apart' => $apart];
    }

    /**
     * The billing day of a day of the month, as an account counted from it has it.
     *
     * @param  string  $day  A day in the year counted in, `Y-m-d`.
     * @param  int  $dayOfMonth  The day of the month, 1 to 31.
     */
    private static function billingDay(string $day, int $dayOfMonth): BillingDay
    {
        return new BillingDay(sprintf('%s-01-%02d', substr($day, 0, 4), $dayOfMonth));
    }

    /**
     * The billing day of the month the day after a last paid day is counted back by: its own day, or, where
     * it is the last day of a short month, the later day of the month that the terms of this mark recorded
     * before fall on most, so a renewal day of the 29th to the 31st counts the same days in every month
     * (PAY-33) and a later run derives the days it derived before.
     *
     * @param  Membership  $membership  The membership.
     * @param  PeriodSource  $mark  What marks the terms.
     * @param  string  $paidThrough  The record's last paid day, `Y-m-d`.
     */
    private function dayOfMonth(Membership $membership, PeriodSource $mark, string $paidThrough): int
    {
        $anchor = MembershipDetails::addDays($paidThrough, 1);
        $own = (int) substr($anchor, 8, 2);
        if (substr(MembershipDetails::addDays($anchor, 1), 8, 2) !== '01') {
            return $own;
        }
        $starts = array_values(array_map(strval(...), MembershipPeriod::query()->where('membership_id', $membership->id)->where('recorded_by', $mark->value)->pluck('starts_on')->all()));
        $best = $own;
        $most = -1;
        for ($day = $own; $day <= 31; $day++) {
            $billing = self::billingDay($anchor, $day);
            $on = count(array_filter($starts, static fn (string $start): bool => $billing->isOn($start)));
            if ($on > $most) {
                [$best, $most] = [$day, $on];
            }
        }

        return $best;
    }

    /**
     * Write a membership's terms of one mark, in a transaction of its own: each derived term not recorded
     * is recorded; one recorded with the same first day that reads later is corrected to the day derived;
     * one whose first day is not derived now is left and listed, and corrected to the last paid day where
     * it reads later. A write the writer refuses is listed with its words, and nothing of it is kept.
     *
     * @param  Membership  $membership  The membership, which the source bills.
     * @param  list<array{0: string, 1: string}>  $terms  The terms derived, each its first and last day.
     * @param  string  $paidThrough  The record's last paid day, `Y-m-d`.
     * @param  PeriodSource  $mark  What worked them out.
     * @param  ImportedMembership  $imported  The record that writes the membership.
     * @param  Person  $payer  Who pays for it.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function write(Membership $membership, array $terms, string $paidThrough, PeriodSource $mark, ImportedMembership $imported, Person $payer, ImportTally $tally): void
    {
        try {
            $moved = $this->connections->connection()->transaction(function () use ($membership, $terms, $paidThrough, $mark): bool {
                $recorded = MembershipPeriod::query()->where('membership_id', $membership->id)->where('recorded_by', $mark->value)->orderBy('id')->get()->all();
                $ends = [];
                $latest = [];
                foreach ($recorded as $period) {
                    $ends[$period->id] = $this->memberships->getPaidThrough($period);
                    $latest[$period->starts_on] = max($latest[$period->starts_on] ?? '', (string) $ends[$period->id]);
                }
                $derived = [];
                foreach ($terms as [$starts, $endsOn]) {
                    $derived[$starts] = $endsOn;
                    if (! isset($latest[$starts]) || $latest[$starts] < $endsOn) {
                        $period = $this->memberships->recordPeriod($membership, $starts, $endsOn, MembershipWriter::Import, $mark);
                        if ($period instanceof Refusal) {
                            throw new RecordRefused($period);
                        }
                    }
                }
                $moved = false;
                foreach ($recorded as $period) {
                    $most = $derived[$period->starts_on] ?? null;
                    if ($most === null) {
                        $moved = true;
                        $most = $paidThrough;
                    }
                    $end = $ends[$period->id];
                    $target = max($most, $period->starts_on);
                    if ($end !== null && $target < $end) {
                        $correction = $this->memberships->correctPeriod($period, $target, MembershipWriter::Import);
                        if ($correction instanceof Refusal) {
                            throw new RecordRefused($correction);
                        }
                    }
                }

                return $moved;
            });
        } catch (RecordRefused $refused) {
            $tally->refused(ImportType::Memberships->value, $imported->externalId, $refused->refusal->message, $payer->id, $this->membershipLine($membership, 'Correct it here'));

            return;
        }
        if ($moved) {
            $tally->difference(ImportType::Memberships->value, $imported->externalId, 'A term worked out before no longer begins where the source now says, so it is left as it was.', $payer->id, $this->membershipLine($membership, 'Correct the term here'));
        }
    }

    /**
     * What a line about a membership whose terms were written says beside its reason: its plan's name and the
     * membership, with a step done on its page.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $step  What settles it.
     */
    private function membershipLine(Membership $membership, string $step): LineDetails
    {
        return new LineDetails($this->plans->now($membership)->name, null, PluginReferenceType::Membership, $membership->id, $step, ImportStepPlace::Here);
    }

    /**
     * Whether a payment plugin is in use, by its row key.
     *
     * @param  int  $pluginKey  The plugin's row key.
     */
    private function inUse(int $pluginKey): bool
    {
        foreach ($this->registry->ofCapability(Capability::PaymentInterface) as $plugin) {
            if ($plugin->recordId === $pluginKey) {
                return true;
            }
        }

        return false;
    }

    /**
     * How many months one term of a plan is.
     *
     * @param  PlanTerm  $term  The plan's term.
     */
    private static function months(PlanTerm $term): int
    {
        return match ($term) {
            PlanTerm::Monthly => 1,
            PlanTerm::Yearly => 12,
        };
    }
}
