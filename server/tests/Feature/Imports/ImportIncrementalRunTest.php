<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\PaymentSubscriptionPayment;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportRunState;
use App\Enums\Imports\ImportRunType;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\PeriodSource;
use App\Models\Imports\ImportLink;
use App\Models\Ledger\Invoice;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Person;
use App\Services\Imports\ImportEngine;
use App\Services\Imports\MoneyImport;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportRunRecord;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\People\NewPerson;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Integrations\FakePaymentGateway;

/**
 * An incremental import run (docs/design.md MIG-3, MIG-6): it reads what changed at the source since the
 * start of the newest finished run that wrote what it read, less a day, and the payers of the documents made
 * since, as people, as memberships and by every document; it brings a changed person up to date and leaves
 * an unchanged one; it compares nothing, lists nothing as gone and reads no payment company's record; a
 * failed one moves the next one's moment not at all; it is refused before a full run has finished for
 * real; what it could not place can be linked by hand; it rebuilds the past terms only of a payer whose
 * documents it read whole; and it changes no payer of a household it knows.
 */
final class ImportIncrementalRunTest extends ImportsTestCase
{
    /** A plan's price for one term, as the fixture makes it. */
    private const int PRICE = 2500;

    private FakePaymentGateway $provider;

    private CarbonImmutable $old;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = new FakePaymentGateway;
        $this->swap(FakePaymentGateway::class, $this->provider);
        $this->old = CarbonImmutable::now()->subDays(5);
    }

    public function test_it_asks_for_what_changed_since_the_newest_finished_runs_start_less_a_day(): void
    {
        $source = $this->changesSource(['readsGroups', 'readsEvents']);
        $this->held->hold($source->name(), self::changed(self::personRecord('p1', 'Ash Sample'), $this->old));
        $full = $this->importFrom($source);
        $this->held->forgetRequests($source->name());

        $run = $this->incremental($source);

        $since = CarbonImmutable::instance($full->startedAt ?? $full->createdAt)->subDay()->format('Y-m-d H:i:s.u');
        $this->assertSame($since, CarbonImmutable::instance($run->changedSince ?? new \DateTimeImmutable)->format('Y-m-d H:i:s.u'));
        $asked = array_map(static fn (array $one): array => [$one[0]->type->value, $one[0]->outline, $one[0]->changedSince === null ? null : CarbonImmutable::instance($one[0]->changedSince)->format('Y-m-d H:i:s.u'), $one[0]->onlyPeople], array_filter($this->held->requestsOf($source->name()), static fn (array $one): bool => $one[0]->cursor === null));
        foreach ([['people', false], ['memberships', false], ['invoices', true], ['payments', true], ['groups', false], ['events', true]] as [$type, $outline]) {
            $this->assertContains([$type, $outline, $since, null], $asked, "The {$type} are asked for with the moment.");
        }
    }

    public function test_the_payers_of_documents_made_since_are_read_again_by_their_ids_and_their_documents_whole(): void
    {
        $source = $this->changesSource();
        $this->held->hold($source->name(), self::changed(self::personRecord('p1', 'Ash Sample'), $this->old), self::changed(self::personRecord('p2', 'Birch Sample'), $this->old));
        $this->importFrom($source);
        $this->held->hold($source->name(), self::changed(self::invoice('inv-1', 'p1', $this->day(-1), 1000), CarbonImmutable::now()), self::changed(self::payment('pay-1', 'p1', 1000, $this->day(-1), 'inv-1'), CarbonImmutable::now()));
        $this->held->forgetRequests($source->name());

        $this->incremental($source);

        $byPeople = array_values(array_map(static fn (array $one): array => [$one[0]->type->value, $one[0]->outline, $one[0]->changedSince !== null], array_filter($this->held->requestsOf($source->name()), static fn (array $one): bool => $one[0]->cursor === null && $one[0]->onlyPeople === ['p1'])));
        $this->assertSame([['people', false, false], ['memberships', false, false], ['invoices', false, false], ['payments', false, false]], $byPeople, 'The payer is read as a person, as memberships and by every document, and nobody else is.');
        $this->assertSame(1, $this->stored(Invoice::class)->where('origin_key', MoneyImport::invoiceKey($source->id->value, 'inv-1'))->count());
    }

    public function test_a_person_changed_since_is_brought_up_to_date_and_one_not_changed_is_left(): void
    {
        $source = $this->changesSource();
        $this->held->hold($source->name(), self::changed(self::personRecord('p1', 'Ash Sample'), $this->old), self::changed(self::personRecord('p2', 'Birch Sample'), $this->old));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::changed(self::personRecord('p1', 'Ash Renamed'), CarbonImmutable::now()), self::changed(self::personRecord('p2', 'Birch Renamed'), $this->old));

        $run = $this->incremental($source);

        $this->assertSame(ImportRunState::Finished, $run->state);
        $this->assertSame('Ash Renamed', $this->person($source, 'p1')->legal_name);
        $this->assertSame('Birch Sample', $this->person($source, 'p2')->legal_name, 'The source says it has not changed, so it is not read.');
    }

    public function test_it_compares_nothing_lists_nothing_as_gone_and_reads_no_payment_companys_record(): void
    {
        $source = $this->changesSource();
        $this->paymentPlugin([PaymentAbility::ReportsSubscriptions, PaymentAbility::ReadsSubscriptionPayments]);
        $this->mapPlans($source, ['level' => $this->memberships->plan()]);
        $key = 'I-'.strtoupper(bin2hex(random_bytes(6)));
        $subscriber = [self::changed(self::personRecord('f1', 'Fern Sample', [ImportFields::SUBSCRIPTION_REFERENCE => $key]), $this->old), self::changed($this->accountRecord('f1:level', 'f1', $this->endOf(1)), $this->old)];
        $this->provider->subscriptionPayments[] = new PaymentSubscriptionPayment($key, 'PAY-'.$key, new Money(self::PRICE, 'USD'), $this->noonOf($this->offset($this->firstOf(1), -1)), 'payer@example.org');
        $this->held->hold($source->name(), ...[...$subscriber, self::changed(self::personRecord('g1', 'Gone Sample'), $this->old)]);
        $this->importFrom($source);
        $this->importFrom($source);
        $this->assertNotSame([], $this->provider->subscriptionPaymentsAsked, 'A full run reads the payment company\'s record.');
        $this->provider->subscriptionPaymentsAsked = [];
        $this->held->clear($source->name());
        $this->held->hold($source->name(), ...$subscriber);

        $run = $this->incremental($source);

        $this->assertSame(ImportRunState::Finished, $run->state);
        $this->assertSame([], $this->comparison($run));
        $this->assertSame(0, DB::table('import_unplaced_records')->where('import_run_id', $run->id)->where('gone', true)->count(), 'A person the source no longer gives is not listed as gone.');
        $this->assertSame(1, $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Person->value)->where('source_reference', 'g1')->whereNull('ended_at')->count());
        $this->assertSame([], $this->provider->subscriptionPaymentsAsked);
    }

    public function test_a_failed_incremental_run_leaves_the_next_ones_moment_at_the_newest_finished_run(): void
    {
        $source = $this->changesSource();
        $this->held->hold($source->name(), self::changed(self::personRecord('p1', 'Ash Sample'), $this->old));
        $full = $this->importFrom($source);
        $this->held->refuseReads($source->name(), [1], new Refusal(RefusalCode::InvalidArgument, 'The source could not read that.', 'Refused.'));

        $failed = $this->incremental($source);
        $next = $this->incremental($source);

        $this->assertSame(ImportRunState::Failed, $failed->state);
        $this->assertSame(ImportRunState::Finished, $next->state);
        $this->assertEquals($failed->changedSince, $next->changedSince);
        $this->assertEquals(CarbonImmutable::instance($full->startedAt ?? $full->createdAt)->subDay()->toDateTimeImmutable(), $next->changedSince);
    }

    public function test_it_is_refused_while_no_full_run_has_finished_for_real(): void
    {
        $source = $this->changesSource();
        $this->importFrom($source, true);

        $refused = $this->app->make(ImportEngine::class)->runNow($source, false, null, $this->ids->next(), ImportRunType::Incremental);

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::FullRunNeeded, $refused->code, 'A dry full run is no run to follow.');
    }

    public function test_what_it_could_not_place_can_be_linked_by_hand_as_can_what_a_full_run_listed_and_the_gone_list_is_the_full_runs(): void
    {
        $source = $this->changesSource();
        $waiting = self::changed(self::personRecord('w1', 'Wren Sample', [ImportFields::EMAIL => $this->typedEmail('Wren Sample')]), $this->old);
        $this->held->hold($source->name(), $waiting, self::changed(self::personRecord('g1', 'Gone Sample'), $this->old));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $waiting);
        $this->importFrom($source);
        $this->held->hold($source->name(), self::changed(self::personRecord('w2', 'Willow Sample', [ImportFields::EMAIL => $this->typedEmail('Willow Sample')]), CarbonImmutable::now()));

        $run = $this->incremental($source);

        $this->assertSame(ImportRunState::Finished, $run->state);
        $runs = $this->runs();
        $this->assertTrue($runs->latestListsAsNotPlaced((int) $source->recordId, ImportType::People, 'w2'), 'The incremental run listed it.');
        $this->assertTrue($runs->latestListsAsNotPlaced((int) $source->recordId, ImportType::People, 'w1'), 'The full run before it listed it.');
        $this->assertTrue($runs->latestListsAsGone((int) $source->recordId, ImportType::People->value, 'g1'), 'What is gone comes from the full run alone.');
    }

    public function test_it_rebuilds_the_past_terms_of_a_payer_whose_documents_it_read_whole_and_leaves_another_payers(): void
    {
        $source = $this->changesSource([], false);
        $this->mapPlans($source, ['level' => $this->memberships->plan()]);
        $this->held->hold($source->name(), ...[
            ...$this->member('a1', $this->endOf(1), ['ai1' => $this->firstOf(1), 'ai2' => $this->firstOf(2)], $this->old),
            ...$this->member('b1', $this->endOf(1), ['bi1' => $this->firstOf(1), 'bi2' => $this->firstOf(2)], $this->old),
        ]);
        $this->importFrom($source);
        $this->assertCount(2, $this->termsOf($this->linkedMembership($source, 'b1:level')));
        $before = $this->termsOf($this->linkedMembership($source, 'b1:level'));
        $this->held->clear($source->name());
        $this->held->hold($source->name(), ...[
            ...$this->member('a1', $this->endOf(0), ['ai1' => $this->firstOf(1), 'ai2' => $this->firstOf(2)], $this->old),
            self::changed(self::invoice('ai0', 'a1', $this->offset($this->firstOf(0), -7), self::PRICE, true), CarbonImmutable::now()),
            self::changed(self::payment('pay-ai0', 'a1', self::PRICE, $this->offset($this->firstOf(0), -7), 'ai0'), CarbonImmutable::now()),
            self::changed($this->accountRecord('a1:level', 'a1', $this->endOf(0)), CarbonImmutable::now()),
            ...$this->member('b1', $this->endOf(0), ['bi1' => $this->firstOf(1), 'bi2' => $this->firstOf(2)], $this->old),
            self::changed($this->accountRecord('b1:level', 'b1', $this->endOf(0)), CarbonImmutable::now()),
        ]);

        $run = $this->incremental($source);

        $this->assertSame(ImportRunState::Finished, $run->state);
        $this->assertContains([$this->firstOf(0), $this->endOf(0)], $this->termsOf($this->linkedMembership($source, 'a1:level')), 'Every document of the payer was read, so the terms are rebuilt from them.');
        $this->assertSame($before, $this->termsOf($this->linkedMembership($source, 'b1:level')), 'This run did not read the payer\'s documents whole, so its terms stand.');
    }

    public function test_reading_one_member_of_a_known_household_changes_its_payer_no_more_and_lists_it_as_missing_none_while_a_new_one_is_made(): void
    {
        $source = $this->changesSource();
        $mail = $this->tail();
        $member = static fn (string $id, string $group, bool $pays, CarbonImmutable $at): ImportedRecord => self::changed(self::personRecord($id, "Sample {$id}", [ImportFields::EMAIL => "{$id}-{$mail}@example.org", ImportFields::HOUSEHOLD_REFERENCE => $group, ImportFields::HOUSEHOLD_PAYER => $pays]), $at);
        $this->held->hold($source->name(), $member('p1', 'b1', true, $this->old), $member('p2', 'b1', false, $this->old), $member('p3', 'b1', false, $this->old));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $member('p1', 'b1', true, $this->old), $member('p2', 'b1', false, CarbonImmutable::now()), $member('p3', 'b1', false, $this->old), $member('p4', 'b2', true, CarbonImmutable::now()), $member('p5', 'b2', false, CarbonImmutable::now()));

        $run = $this->incremental($source);

        $households = $this->app->make(HouseholdRepository::class);
        $known = $households->findForPerson($this->person($source, 'p1'));
        $this->assertNotNull($known);
        $this->assertSame($this->person($source, 'p1')->id, $households->getPayer($known)->id);
        $this->assertSame([], array_values(array_filter($this->notPlacedOf($run), static fn (mixed $line): bool => $line->type === 'household')), 'The household read through one member is not listed as having no payer.');
        $made = $households->findForPerson($this->person($source, 'p4'));
        $this->assertNotNull($made, 'A household not known yet is made from the records read.');
        $this->assertSame($this->person($source, 'p4')->id, $households->getPayer($made)->id);
    }

    /**
     * Start an incremental run and work it at once.
     *
     * @param  InstalledPlugin  $source  The source.
     */
    private function incremental(InstalledPlugin $source): ImportRunRecord
    {
        $run = $this->app->make(ImportEngine::class)->runNow($source, false, null, $this->ids->next(), ImportRunType::Incremental);
        $this->assertInstanceOf(ImportRunRecord::class, $run);
        $this->assertSame(ImportRunType::Incremental, $run->type);

        return $run;
    }

    /**
     * An import source of the test's own that reads what changed since a moment, people, memberships,
     * invoices and payments, as outlines where it is told to, and any more types a test names.
     *
     * @param  list<string>  $more  Further abilities.
     * @param  bool  $outlines  Whether it gives outlines.
     */
    private function changesSource(array $more = [], bool $outlines = true): InstalledPlugin
    {
        return $this->source(['readsChangesSince', 'readsInvoices', 'readsPayments', ...($outlines ? ['readsOutlines'] : []), ...$more]);
    }

    /**
     * A record as the source says it last changed at a moment.
     *
     * @param  ImportedRecord  $record  The record.
     * @param  CarbonImmutable  $at  When.
     */
    private static function changed(ImportedRecord $record, CarbonImmutable $at): ImportedRecord
    {
        return new ImportedRecord($record->type, $record->externalId, $record->fields, $at->toDateTimeImmutable());
    }

    /**
     * The person here a source's person record is linked to.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $reference  The source's id for the person.
     */
    private function person(InstalledPlugin $source, string $reference): Person
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Person->value)->where('source_reference', $reference)->sole();

        return $this->stored(Person::class)->whereKey($link->localId())->sole();
    }

    /**
     * A person, the record of their membership in force and their paid renewal invoices, each paid on its
     * day, as the source holds them, all changed at one moment.
     *
     * @param  string  $personRef  The source's id for the person.
     * @param  string  $paidThrough  The record's last paid day.
     * @param  array<string, string>  $invoices  The day each invoice is counted from, by its id; it is dated a week before.
     * @param  CarbonImmutable  $at  When each last changed.
     * @return list<ImportedRecord>
     */
    private function member(string $personRef, string $paidThrough, array $invoices, CarbonImmutable $at): array
    {
        $records = [self::personRecord($personRef, 'Sample '.$personRef), $this->accountRecord($personRef.':level', $personRef, $paidThrough)];
        foreach ($invoices as $id => $from) {
            $day = $this->offset($from, -7);
            $records[] = self::invoice($id, $personRef, $day, self::PRICE, true);
            $records[] = self::payment('pay-'.$id, $personRef, self::PRICE, $day, $id);
        }

        return array_map(static fn (ImportedRecord $record): ImportedRecord => self::changed($record, $at), $records);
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
     * An invoice of one line, as a source holds it in full: a renewal of one membership term, or a fee.
     *
     * @param  string  $externalId  The source's id.
     * @param  string  $personRef  The source's id for its payer.
     * @param  string  $raisedOn  The day it was raised.
     * @param  int  $amount  What its one line comes to, in minor units.
     * @param  bool  $renewal  Whether it is a renewal of a membership term.
     */
    private static function invoice(string $externalId, string $personRef, string $raisedOn, int $amount, bool $renewal = false): ImportedRecord
    {
        return new ImportedRecord(ImportType::Invoices, $externalId, [
            ImportFields::PERSON_REFERENCE => $personRef,
            ImportFields::RAISED_ON => $raisedOn,
            ImportFields::TOTAL => $amount,
            ImportFields::PAID_AMOUNT => $amount,
            ...($renewal ? [ImportFields::INVOICE_TYPE => 'renewal', ImportFields::lineField(0, ImportFields::LINE_TYPE) => InvoiceLineType::MembershipTerm->value] : []),
            ImportFields::lineField(0, ImportFields::LINE_WORDS) => $renewal ? 'Membership' : 'Workshop fee',
            ImportFields::lineField(0, ImportFields::LINE_AMOUNT) => $amount,
        ]);
    }

    /**
     * A payment of one invoice, as a source holds it in full.
     *
     * @param  string  $externalId  The source's id.
     * @param  string  $personRef  The source's id for who paid.
     * @param  int  $amount  How much, in minor units.
     * @param  string  $receivedOn  The day it was received.
     * @param  string  $pays  The source's id of the invoice it pays.
     */
    private static function payment(string $externalId, string $personRef, int $amount, string $receivedOn, string $pays): ImportedRecord
    {
        return new ImportedRecord(ImportType::Payments, $externalId, [
            ImportFields::PERSON_REFERENCE => $personRef,
            ImportFields::AMOUNT => $amount,
            ImportFields::RECEIVED_ON => $receivedOn,
            ImportFields::PAYMENT_METHOD => 'cash',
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
     * A membership's terms worked out from invoices, oldest first, each as its first day and the day it reads to now.
     *
     * @param  Membership  $membership  The membership.
     * @return list<array{0: string, 1: ?string}>
     */
    private function termsOf(Membership $membership): array
    {
        $memberships = $this->app->make(MembershipRepository::class);
        $terms = array_map(static fn (MembershipPeriod $period): array => [$period->starts_on, $memberships->getPaidThrough($period)], $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->where('recorded_by', PeriodSource::Invoices->value)->get()->all());
        usort($terms, static fn (array $one, array $other): int => $one <=> $other);

        return $terms;
    }

    /**
     * The email address of a person who typed it and never confirmed it, so a record that gives it
     * matches nobody and waits for a person.
     *
     * @param  string  $name  Their name.
     */
    private function typedEmail(string $name): string
    {
        $records = $this->app->make(PersonRepository::class);
        $person = $records->create(new NewPerson(legalName: $name, email: 'typed-'.$this->tail().'@example.org'));

        return (string) $records->getEmail($person)?->value;
    }
}
