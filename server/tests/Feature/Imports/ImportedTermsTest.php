<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\PaymentSubscriptionPayment;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\PeriodSource;
use App\Enums\Memberships\PlanTerm;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPeriodCorrection;
use App\Models\Memberships\Plan;
use App\Services\Imports\ImportedTerms;
use App\Services\Memberships\PlanService;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportRunRecord;
use App\Support\Imports\ImportTally;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewPlan;
use App\Support\System\SystemSettings;
use Tests\Support\Integrations\FakePaymentGateway;

/**
 * A membership's past terms rebuilt by the import from the source's paid membership invoices, and a legacy subscriber's
 * from the payment company's record (MIG-2, MEM-17).
 *
 * The records are shaped as the account gives them: a last paid day and no first day of the present term.
 */
final class ImportedTermsTest extends ImportsTestCase
{
    /** A plan's price for one term, as the fixture makes it. */
    private const int PRICE = 2500;

    private FakePaymentGateway $provider;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = new FakePaymentGateway;
        $this->swap(FakePaymentGateway::class, $this->provider);
    }

    public function test_paid_invoices_dated_ahead_of_their_terms_give_consecutive_terms_ending_on_the_last_paid_day(): void
    {
        $source = $this->moneySource();
        $this->mapPlans($source, ['level' => $this->memberships->plan()]);
        $this->held->hold($source->name(), ...$this->member('a1', $this->endOf(1), [
            'i1' => [$this->firstOf(1), -7],
            'i2' => [$this->firstOf(2), -7],
            'i3' => [$this->firstOf(3), -7],
        ]));

        $run = $this->importFrom($source);

        $membership = $this->linkedMembership($source, 'a1:level');
        $this->assertSame([
            [$this->firstOf(3), $this->endOf(3)],
            [$this->firstOf(2), $this->endOf(2)],
            [$this->firstOf(1), $this->endOf(1)],
        ], $this->termsOf($membership, PeriodSource::Invoices), 'Each invoice gives the term after its own day, and the newest ends on the last paid day.');
        $this->assertSame(MembershipStatus::Good, $this->getStatusOn($membership, $this->firstOf(3)), 'Standing reads the terms whatever marked them.');
        $this->assertContains([ImportedTerms::INVOICE_TERMS, 3, 3], $this->comparison($run));
        $this->assertContains([ImportedTerms::INVOICES_APART, 0, 0], $this->comparison($run));
    }

    public function test_an_invoice_more_than_two_terms_before_the_next_runs_one_term_from_the_day_after_its_own_day_and_the_gap_is_claimed_by_nobody(): void
    {
        $source = $this->moneySource();
        $this->mapPlans($source, ['level' => $this->memberships->plan()]);
        $old = $this->offset($this->firstOf(6), 3);
        $this->held->hold($source->name(), ...$this->member('b1', $this->endOf(1), [
            'i1' => [$this->firstOf(1), -7],
            'i0' => [$this->firstOf(6), 3],
        ]));

        $this->importFrom($source);

        $membership = $this->linkedMembership($source, 'b1:level');
        $from = $this->offset($old, 1);
        $floating = [$from, $this->offset((new \DateTimeImmutable($from))->modify('+1 month')->format('Y-m-d'), -1)];
        $this->assertSame([$floating, [$this->firstOf(1), $this->endOf(1)]], $this->termsOf($membership, PeriodSource::Invoices), 'The invoice is dated on the last paid day of the term before, so its term begins the day after.');
        $this->assertNotSame(MembershipStatus::Good, $this->getStatusOn($membership, $this->firstOf(3)), 'The days between are not claimed as paid.');
    }

    public function test_an_unpaid_and_a_voided_invoice_are_passed_over_an_overlapping_one_is_listed_by_the_payer_and_one_at_an_amount_no_plan_has_gives_a_term_of_the_plan(): void
    {
        $source = $this->moneySource();
        $this->mapPlans($source, ['level' => $this->memberships->plan()]);
        $records = [
            ...$this->member('c1', $this->endOf(1), ['i1' => [$this->firstOf(1), 10], 'twice' => [$this->firstOf(1), 3]]),
            self::invoice('other', 'c1', $this->offset($this->firstOf(2), -7), 3000),
            self::payment('pay-other', 'c1', 3000, $this->offset($this->firstOf(2), -7), 'other'),
            self::invoice('unpaid', 'c1', $this->offset($this->firstOf(3), -7), self::PRICE),
        ];
        $voidedOn = $this->offset($this->firstOf(3), -5);
        $this->held->hold($source->name(), ...[...$records, self::invoice('voided', 'c1', $voidedOn, self::PRICE)]);
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), ...[...$records, self::invoice('voided', 'c1', $voidedOn, self::PRICE, [ImportFields::VOIDED_ON => $voidedOn])]);

        $run = $this->importFrom($source);

        $membership = $this->linkedMembership($source, 'c1:level');
        $this->assertSame([[$this->firstOf(2), $this->endOf(2)], [$this->firstOf(1), $this->endOf(1)]], $this->termsOf($membership, PeriodSource::Invoices), 'The invoice at an amount no plan has gives one term of the membership\'s plan, and the unpaid and the voided ones give none.');
        $listed = array_values(array_filter($this->differencesOf($run), static fn (array $line): bool => $line[0] === ImportType::Invoices->value));
        $this->assertEqualsCanonicalizing([
            ['invoices', 'voided', 'The source voided this invoice, so what was still owed of it was voided here.', $membership->person_id],
            ['invoices', 'twice', 'This invoice is dated inside a term placed already, so it gives no term of its own.', $membership->person_id],
        ], $listed, 'Of the invoices that give no term only the overlapping one is listed; the voided one carries the money\'s own line alone.');
        $this->assertContains([ImportedTerms::INVOICE_TERMS, 5, 2], $this->comparison($run));
    }

    public function test_a_paid_invoice_at_the_price_of_a_yearly_plan_gives_a_year_unless_a_plan_of_another_term_shares_that_price(): void
    {
        $source = $this->moneySource();
        $this->mapPlans($source, ['level' => $this->memberships->plan()]);
        $this->planOf(PlanTerm::Yearly, 30000);
        $this->held->hold($source->name(), ...[
            ...$this->member('y1', $this->endOf(1), ['i1' => [$this->firstOf(1), -7], 'i2' => [$this->firstOf(2), -7]]),
            self::invoice('year', 'y1', $this->offset($this->firstOf(14), -7), 30000),
            self::payment('pay-year', 'y1', 30000, $this->offset($this->firstOf(14), -7), 'year'),
        ]);

        $this->importFrom($source);

        $this->assertSame([
            [$this->firstOf(14), $this->endOf(3)],
            [$this->firstOf(2), $this->endOf(2)],
            [$this->firstOf(1), $this->endOf(1)],
        ], $this->termsOf($this->linkedMembership($source, 'y1:level'), PeriodSource::Invoices), 'The invoice at the yearly plan\'s price gives a term twelve months long, ending the day before the monthly ones.');

        $this->planOf(PlanTerm::Monthly, 30000);
        $this->held->hold($source->name(), ...[
            ...$this->member('y2', $this->endOf(1), ['j1' => [$this->firstOf(1), -7], 'j2' => [$this->firstOf(2), -7]]),
            self::invoice('shared', 'y2', $this->offset($this->firstOf(3), -7), 30000),
            self::payment('pay-shared', 'y2', 30000, $this->offset($this->firstOf(3), -7), 'shared'),
        ]);

        $this->importFrom($source);

        $this->assertSame([
            [$this->firstOf(3), $this->endOf(3)],
            [$this->firstOf(2), $this->endOf(2)],
            [$this->firstOf(1), $this->endOf(1)],
        ], $this->termsOf($this->linkedMembership($source, 'y2:level'), PeriodSource::Invoices), 'Where plans of two terms share the price, the invoice gives one term of the membership\'s plan.');
    }

    public function test_a_later_run_derives_the_same_days_and_writes_nothing_and_a_term_whose_first_day_is_not_derived_is_withdrawn(): void
    {
        $source = $this->moneySource();
        $this->mapPlans($source, ['level' => $this->memberships->plan()]);
        [$first1, $first2, $end0] = [$this->firstOf(1), $this->firstOf(2), $this->endOf(0)];
        $invoices = ['i1' => [$first1, -7], 'i2' => [$first2, -7]];
        $this->held->hold($source->name(), ...$this->member('d1', $this->endOf(1), $invoices));
        $this->importFrom($source);
        $membership = $this->linkedMembership($source, 'd1:level');
        $written = $this->periodRows($membership);

        $this->travel(30)->days();
        $again = $this->importFrom($source);

        $this->assertSame($written, $this->periodRows($membership), 'The same days are derived, so nothing is written.');
        $this->assertSame(0, $this->correctionsOf($membership), 'None of its terms is corrected.');
        $this->assertSame([], $this->membershipLines($again));

        $this->held->clear($source->name());
        $this->held->hold($source->name(), ...$this->member('d1', $end0, $invoices, ['i2']));
        $moved = $this->importFrom($source);

        $memberships = $this->app->make(MembershipRepository::class);
        $from = $this->offset($first1, -6);
        $derived = [$from, $this->offset((new \DateTimeImmutable($from))->modify('+1 month')->format('Y-m-d'), -1)];
        foreach ([$first1, $first2] as $firstDay) {
            $old = $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->where('recorded_by', PeriodSource::Invoices->value)->where('starts_on', $firstDay)->sole();
            $this->assertSame($this->offset($firstDay, -1), $memberships->getPaidThrough($old), 'A term whose first day is not derived is withdrawn: it reads as ending the day before it began.');
            $this->assertSame($this->offset((new \DateTimeImmutable($firstDay))->modify('+1 month')->format('Y-m-d'), -1), $old->paid_through, 'Its own row is never edited.');
        }
        $this->assertContains($derived, $this->termsOf($membership, PeriodSource::Invoices), 'The term derived is recorded.');
        $this->assertNotSame(MembershipStatus::Good, $this->getStatusOn($membership, $first2), 'A withdrawn term covers no day.');
        $this->assertSame([], $this->membershipLines($moved), 'Nothing is listed for a withdrawal.');

        $rows = $this->periodRows($membership);
        $corrections = $this->correctionsOf($membership);
        $this->importFrom($source);

        $this->assertSame($rows, $this->periodRows($membership), 'A third run writes nothing.');
        $this->assertSame($corrections, $this->correctionsOf($membership));
    }

    public function test_a_renewal_day_moved_a_term_past_the_newest_paid_invoice_derives_the_same_terms_and_writes_nothing(): void
    {
        $source = $this->moneySource();
        $this->mapPlans($source, ['level' => $this->memberships->plan()]);
        $invoices = ['i1' => [$this->firstOf(1), -1], 'i2' => [$this->firstOf(2), -1]];
        $this->held->hold($source->name(), ...$this->member('m1', $this->endOf(1), $invoices));
        $this->importFrom($source);
        $membership = $this->linkedMembership($source, 'm1:level');
        $terms = [[$this->firstOf(2), $this->endOf(2)], [$this->firstOf(1), $this->endOf(1)]];
        $this->assertSame($terms, $this->termsOf($membership, PeriodSource::Invoices));
        $written = $this->periodRows($membership);

        $this->held->clear($source->name());
        $this->held->hold($source->name(), ...$this->member('m1', $this->endOf(0), $invoices));
        $run = $this->importFrom($source);

        $this->assertSame($terms, $this->termsOf($membership, PeriodSource::Invoices), 'The newest invoice, dated on the last day of the month before its term, still gives that term.');
        $invoiceRows = static fn (array $rows): array => array_values(array_filter($rows, static fn (array $row): bool => $row['recorded_by'] === PeriodSource::Invoices->value));
        $this->assertSame($invoiceRows($written), $invoiceRows($this->periodRows($membership)), 'No term is written beside another.');
        $this->assertSame(0, $this->correctionsOf($membership), 'None of its terms is corrected.');
        $this->assertSame([], $this->membershipLines($run));
    }

    public function test_the_newest_term_meets_the_span_the_import_saw_itself(): void
    {
        $source = $this->moneySource();
        $this->mapPlans($source, ['level' => $this->memberships->plan()]);
        $this->held->hold($source->name(), ...$this->member('e1', $this->endOf(0), ['i1' => [$this->firstOf(0), -7]]));

        $this->importFrom($source);

        $membership = $this->linkedMembership($source, 'e1:level');
        $this->assertSame([[$this->firstOf(0), $this->endOf(0)]], $this->termsOf($membership, PeriodSource::Invoices));
        $this->assertSame([[$this->day(0), $this->endOf(0)]], $this->termsOf($membership, PeriodSource::Import), 'The span seen from the day of the run stays beside it.');
        $this->assertSame(MembershipStatus::Good, $this->getStatusOn($membership, $this->firstOf(0)), 'The term reaches back before the first run.');
    }

    public function test_a_legacy_subscribers_terms_come_from_the_payment_companys_record_of_its_payments(): void
    {
        $source = $this->moneySource();
        $provider = $this->paymentPlugin([PaymentAbility::ReportsSubscriptions, PaymentAbility::ReadsSubscriptionPayments]);
        $this->mapPlans($source, ['level' => $this->memberships->plan()]);
        $key = 'I-'.strtoupper(bin2hex(random_bytes(6)));
        $this->held->hold($source->name(), self::personRecord('f1', 'Fern Sample', [ImportFields::SUBSCRIPTION_REFERENCE => $key]), $this->accountRecord('f1:level', 'f1', $this->endOf(1)));
        foreach ([1, 2] as $back) {
            $this->provider->subscriptionPayments[] = new PaymentSubscriptionPayment($key, 'PAY-'.$key.'-'.$back, new Money(self::PRICE, 'USD'), $this->noonOf($this->offset($this->firstOf($back), -1)), 'payer@example.org');
        }
        $this->importFrom($source);

        $run = $this->importFrom($source);

        $membership = $this->linkedMembership($source, 'f1:level');
        $this->assertSame([[$this->firstOf(2), $this->endOf(2)], [$this->firstOf(1), $this->endOf(1)]], $this->termsOf($membership, PeriodSource::ProviderPayments));
        $this->assertSame([], $this->termsOf($membership, PeriodSource::Invoices));
        $this->assertContains([ImportedTerms::PROVIDER_TERMS, 2, 2], $this->comparison($run));
        $this->assertNotSame([], $this->provider->subscriptionPaymentsAsked, 'The plugin is asked.');
        $this->assertNotNull($provider->recordId);
    }

    public function test_a_renewal_day_of_the_31st_moved_to_the_last_day_of_a_short_month_derives_the_same_days(): void
    {
        $source = $this->moneySource();
        $this->mapPlans($source, ['level' => $this->memberships->plan()]);
        $year = (int) substr($this->day(0), 0, 4) - 1;
        $on = static fn (int $month, int $day): string => (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->modify('+'.($day - 1).' days')->format('Y-m-d');
        $february = $on(3, 0);
        $invoices = ['i1' => [$on(1, 31), -7], 'i2' => [$february, -7]];
        $this->held->hold($source->name(), ...$this->member('w1', $on(3, 30), $invoices));
        $this->importFrom($source);
        $membership = $this->linkedMembership($source, 'w1:level');
        $this->assertSame([[$on(1, 31), $this->offset($february, -1)], [$february, $on(3, 30)]], $this->termsOf($membership, PeriodSource::Invoices));

        $this->held->clear($source->name());
        $this->held->hold($source->name(), ...$this->member('w1', $on(4, 29), [...$invoices, 'i3' => [$on(3, 31), -7]]));
        $run = $this->importFrom($source);

        $this->assertSame([[$on(1, 31), $this->offset($february, -1)], [$february, $on(3, 30)], [$on(3, 31), $on(4, 29)]], $this->termsOf($membership, PeriodSource::Invoices), 'The renewal day stays the 31st: no term moves and none is written beside another.');
        $this->assertSame([], array_values(array_filter($this->differencesOf($run), static fn (array $line): bool => $line[0] === ImportType::Memberships->value)), 'Nothing is listed as moved.');
    }

    public function test_a_subscription_the_companys_record_holds_no_payment_of_is_listed_and_its_terms_are_left(): void
    {
        $source = $this->moneySource();
        $this->paymentPlugin([PaymentAbility::ReportsSubscriptions, PaymentAbility::ReadsSubscriptionPayments]);
        $this->mapPlans($source, ['level' => $this->memberships->plan()]);
        $key = $this->subscriber($source, 'k1');
        $this->provider->subscriptionPayments[] = new PaymentSubscriptionPayment('I-SOMEONEELSE01', 'PAY-ELSE-1', new Money(self::PRICE, 'USD'), $this->noonOf($this->offset($this->firstOf(1), -1)), null);

        $run = $this->importFrom($source);

        $this->assertSame([], $this->termsOf($this->linkedMembership($source, 'k1:level'), PeriodSource::ProviderPayments));
        $this->assertContains([ImportTally::LEGACY_SUBSCRIPTION_TYPE, $key, 'This subscription\'s terms are not worked out from the payment company\'s record, since the company\'s record holds no payments of it.'], $this->notPlacedLines($run));
    }

    public function test_a_plugin_that_cannot_read_the_payments_lists_the_subscription_and_is_never_asked(): void
    {
        $source = $this->moneySource();
        $this->paymentPlugin([PaymentAbility::ReportsSubscriptions]);
        $this->mapPlans($source, ['level' => $this->memberships->plan()]);
        $key = $this->subscriber($source, 'g1');

        $run = $this->importFrom($source);

        $this->assertSame([], $this->termsOf($this->linkedMembership($source, 'g1:level'), PeriodSource::ProviderPayments));
        $this->assertContains([ImportTally::LEGACY_SUBSCRIPTION_TYPE, $key, 'This subscription\'s terms are not worked out from the payment company\'s record: its payment plugin cannot read the payments the payment company took.'], $this->notPlacedLines($run));
        $this->assertSame([], $this->provider->subscriptionPaymentsAsked);
    }

    public function test_a_read_the_payment_company_refuses_lists_the_subscription_and_the_run_goes_on(): void
    {
        $source = $this->moneySource();
        $this->paymentPlugin([PaymentAbility::ReportsSubscriptions, PaymentAbility::ReadsSubscriptionPayments]);
        $this->mapPlans($source, ['level' => $this->memberships->plan()]);
        $this->provider->answersWrong['listSubscriptionPayments'] = 'settingsNeeded';
        $key = $this->subscriber($source, 'h1');

        $run = $this->importFrom($source);

        $this->assertSame([], $this->termsOf($this->linkedMembership($source, 'h1:level'), PeriodSource::ProviderPayments));
        $this->assertContains([ImportTally::LEGACY_SUBSCRIPTION_TYPE, $key, 'This subscription\'s terms are not worked out from the payment company\'s record: the payment company could not be read: Let the plugin search the account\'s transactions in the company\'s settings.'], $this->notPlacedLines($run));
        $this->assertNull($this->reread($run)->failure, 'The run goes on.');
    }

    /**
     * A plan of a term and a price, beside the membership's.
     *
     * @param  PlanTerm  $term  Its term.
     * @param  int  $price  Its price for one term, in minor units.
     */
    private function planOf(PlanTerm $term, int $price): Plan
    {
        $plan = $this->app->make(PlanService::class)->create(new NewPlan(
            name: 'Sample Plan '.bin2hex(random_bytes(4)),
            price: new Money($price, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY)),
            term: $term,
            peopleCovered: 1,
            gracePeriodSeconds: 7 * Plan::SECONDS_A_DAY,
            needsApproval: false,
            publicCanBuy: true,
        ));
        $this->assertInstanceOf(Plan::class, $plan);

        return $plan;
    }

    /**
     * Hold a person whose record names a legacy subscription, with their membership in force, and run the
     * import once, which records the subscription; answer the subscription's id.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $personRef  The source's id for the person.
     */
    private function subscriber(InstalledPlugin $source, string $personRef): string
    {
        $key = 'I-'.strtoupper(bin2hex(random_bytes(6)));
        $this->held->hold($source->name(), self::personRecord($personRef, 'Sample '.$personRef, [ImportFields::SUBSCRIPTION_REFERENCE => $key]), $this->accountRecord($personRef.':level', $personRef, $this->endOf(1)));
        $this->importFrom($source);

        return $key;
    }

    /**
     * What a run listed as not placed, each as its type, reference and reason.
     *
     * @param  ImportRunRecord  $run  The run.
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function notPlacedLines(ImportRunRecord $run): array
    {
        return array_map(static fn (UnplacedEntry $entry): array => [$entry->type, $entry->sourceReference, $entry->reason], $this->notPlacedOf($run));
    }

    /**
     * A source of the test's own that reads people, memberships, invoices and payments.
     */
    private function moneySource(): InstalledPlugin
    {
        return $this->source(['readsInvoices', 'readsPayments']);
    }

    /**
     * A person, the record of their membership in force, and their paid invoices of one term of the
     * plan, each with a payment of it on its day, as the account gives them.
     *
     * @param  string  $personRef  The source's id for the person.
     * @param  string  $paidThrough  The record's last paid day.
     * @param  array<string, array{0: string, 1: int}>  $invoices  Each invoice by the source's id: the day it is counted from and how many days after it it is dated.
     * @param  list<string>  $voided  The source's ids of those the source voided.
     * @return list<ImportedRecord>
     */
    private function member(string $personRef, string $paidThrough, array $invoices, array $voided = []): array
    {
        $records = [self::personRecord($personRef, 'Sample '.$personRef), $this->accountRecord($personRef.':level', $personRef, $paidThrough)];
        foreach ($invoices as $id => [$from, $days]) {
            $day = $this->offset($from, $days);
            $records[] = self::invoice($id, $personRef, $day, self::PRICE, in_array($id, $voided, true) ? [ImportFields::VOIDED_ON => $day] : []);
            if (! in_array($id, $voided, true)) {
                $records[] = self::payment('pay-'.$id, $personRef, self::PRICE, $day, $id);
            }
        }

        return $records;
    }

    /**
     * A membership as the account gives it: in force, its last paid day, and no first day of that span.
     *
     * @param  string  $externalId  The source's id.
     * @param  string  $personRef  The source's id for its person.
     * @param  string  $paidThrough  Its last paid day.
     */
    private function accountRecord(string $externalId, string $personRef, string $paidThrough): ImportedRecord
    {
        return new ImportedRecord(ImportType::Memberships, $externalId, [
            ImportFields::PERSON_REFERENCE => $personRef,
            ImportFields::PLAN_REFERENCE => 'level',
            ImportFields::PAID_THROUGH => $paidThrough,
            ImportFields::IN_FORCE => true,
            ImportFields::MEMBER_SINCE => $this->day(-900),
        ]);
    }

    /**
     * A renewal invoice with one membership term line, as a source holds it.
     *
     * @param  string  $externalId  The source's id.
     * @param  string  $personRef  The source's id for its payer.
     * @param  string  $raisedOn  The day it was raised.
     * @param  int  $amount  Its membership term's amount.
     * @param  array<string, string|int|float|bool|null>  $more  Other fields.
     */
    private static function invoice(string $externalId, string $personRef, string $raisedOn, int $amount, array $more = []): ImportedRecord
    {
        return new ImportedRecord(ImportType::Invoices, $externalId, [
            ImportFields::PERSON_REFERENCE => $personRef,
            ImportFields::RAISED_ON => $raisedOn,
            ImportFields::INVOICE_TYPE => 'renewal',
            ImportFields::lineField(0, ImportFields::LINE_WORDS) => 'Membership',
            ImportFields::lineField(0, ImportFields::LINE_AMOUNT) => $amount,
            ImportFields::lineField(0, ImportFields::LINE_TYPE) => InvoiceLineType::MembershipTerm->value,
            ...$more,
        ]);
    }

    /**
     * A payment of one invoice, as a source holds it.
     *
     * @param  string  $externalId  The source's id.
     * @param  string  $personRef  The source's id for who paid.
     * @param  int  $amount  How much.
     * @param  string  $receivedOn  The day it was received.
     * @param  string  $pays  The source's id of the invoice it pays.
     */
    private static function payment(string $externalId, string $personRef, int $amount, string $receivedOn, string $pays): ImportedRecord
    {
        return new ImportedRecord(ImportType::Payments, $externalId, [
            ImportFields::PERSON_REFERENCE => $personRef,
            ImportFields::AMOUNT => $amount,
            ImportFields::RECEIVED_ON => $receivedOn,
            ImportFields::PAYMENT_METHOD => 'plugin',
            ImportFields::paysField(0) => $pays,
        ]);
    }

    /**
     * The first day of a month some months before this one.
     *
     * @param  int  $monthsBack  How many months back; 0 for this month.
     */
    private function firstOf(int $monthsBack): string
    {
        return (new \DateTimeImmutable(substr($this->day(0), 0, 7).'-01'))->modify("-{$monthsBack} months")->format('Y-m-d');
    }

    /**
     * The last day of a month some months before this one.
     *
     * @param  int  $monthsBack  How many months back; 0 for this month.
     */
    private function endOf(int $monthsBack): string
    {
        return $this->offset($this->firstOf($monthsBack - 1), -1);
    }

    /**
     * A day some days after another.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  int  $days  How many days on; negative goes back.
     */
    private function offset(string $day, int $days): string
    {
        return (new \DateTimeImmutable($day))->modify("{$days} days")->format('Y-m-d');
    }

    /**
     * Noon of a day in the organization's time zone.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    private function noonOf(string $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day.' 12:00:00', new \DateTimeZone($this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE)));
    }

    /**
     * The membership a source's membership record is linked to.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id.
     */
    private function linkedMembership(InstalledPlugin $source, string $externalId): Membership
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Membership->value)->where('source_reference', $externalId)->sole();

        return $this->stored(Membership::class)->whereKey($link->localId())->sole();
    }

    /**
     * A membership's spans of one mark, oldest first, each as its first day and the day it reads to now.
     *
     * @param  Membership  $membership  The membership.
     * @param  PeriodSource  $mark  What recorded them.
     * @return list<array{0: string, 1: ?string}>
     */
    private function termsOf(Membership $membership, PeriodSource $mark): array
    {
        $memberships = $this->app->make(MembershipRepository::class);
        $terms = array_map(static fn (MembershipPeriod $period): array => [$period->starts_on, $memberships->getPaidThrough($period)], $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->where('recorded_by', $mark->value)->get()->all());
        usort($terms, static fn (array $one, array $other): int => $one <=> $other);

        return $terms;
    }

    /**
     * How many corrections a membership's spans have.
     *
     * @param  Membership  $membership  The membership.
     */
    private function correctionsOf(Membership $membership): int
    {
        return $this->stored(MembershipPeriodCorrection::class)->whereIn('membership_period_id', $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->select('id'))->count();
    }

    /**
     * What a run listed of the memberships, as differences.
     *
     * @param  ImportRunRecord  $run  The run.
     * @return list<array<int, mixed>>
     */
    private function membershipLines(ImportRunRecord $run): array
    {
        return array_values(array_filter($this->differencesOf($run), static fn (array $line): bool => $line[0] === ImportType::Memberships->value));
    }

    /**
     * Every span row of a membership, as stored.
     *
     * @param  Membership  $membership  The membership.
     * @return list<array<string, mixed>>
     */
    private function periodRows(Membership $membership): array
    {
        return array_values($this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->orderBy('id')->get()->map(static fn (MembershipPeriod $period): array => $period->getAttributes())->all());
    }

    /**
     * A membership's standing at noon of a day.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $day  The day, `Y-m-d`.
     */
    private function getStatusOn(Membership $membership, string $day): MembershipStatus
    {
        return $this->app->make(MembershipStatuses::class)->getMembershipStatusAt($membership, $this->noonOf($day));
    }
}
