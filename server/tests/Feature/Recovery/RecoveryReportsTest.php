<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Notifications\Channel;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Models\Ledger\Invoice;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryClosure;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Notifications\MessageDelivery;
use App\Services\Notifications\MessageRecords;
use App\Services\Recovery\RecoveryCaseNotes;
use App\Services\Recovery\RecoveryClosures;
use App\Services\Recovery\RecoveryNotices;
use App\Services\Recovery\RecoveryReader;
use App\Services\Recovery\Reports\RecoveryByStepReport;
use App\Services\Recovery\Reports\RecoveryCaseListReport;
use App\Services\Recovery\Reports\RecoveryResultsReport;
use App\Services\Reports\ReportDefinitions;
use App\Support\ActedBy;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Notifications\Destination;
use App\Support\Notifications\Recipient;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\FakeActorContext;

/**
 * The reports of failed payments (docs/design.md PAY-31, REP-1, REP-2, REP-4, REP-7), each figure worked
 * out by hand: the cases open at a past day's end with what they owed then, the results of the cases
 * opened in a period as they stood at its end, a case recovered after the end counting as open in it, the
 * median days to recover, the step that led to each payment, and where a case stood at a moment before an
 * admin closed it. Each report reads its cases in the same number of statements for two cases and for
 * twelve, and is given only to a caller who lists the cases.
 *
 * Each test moves the clock to a day years ago, in a month of its own, so the days its period covers hold
 * only the cases it opened: the run's database keeps what every other test left.
 */
final class RecoveryReportsTest extends RecoveryTestCase
{
    /** Who runs the reports and sees each payer's name and money. */
    private const array ADMIN = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyRecoveryCaseView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView];

    /** @var list<string> The months the tests of the run started in, `Y-m`. */
    private static array $months = [];

    public function test_the_catalogue_holds_the_three_reports_each_asking_the_permission_that_lists_the_cases(): void
    {
        $definitions = $this->app->make(ReportDefinitions::class);
        $found = [];
        foreach (['recoveryCaseList', 'recoveryResults', 'recoveryByStep'] as $key) {
            $definition = $definitions->find($key);
            $this->assertInstanceOf(ReportDefinition::class, $definition, $key);
            $found[$key] = [$definition->permissions(), $definition->holdsPersonalData(), $definition->isHeavy(), $definition->comparesPeriods()];
        }

        $this->assertSame([
            'recoveryCaseList' => [[Permission::MoneyRecoveryCaseView], true, false, false],
            'recoveryResults' => [[Permission::MoneyRecoveryCaseView], false, false, true],
            'recoveryByStep' => [[Permission::MoneyRecoveryCaseView], false, false, false],
        ], ApiTestCase::withoutTags($found));
    }

    public function test_the_results_count_each_case_opened_in_the_period_as_it_stood_at_its_end(): void
    {
        $first = $this->startAfresh();
        ['case' => $declined, 'invoice' => $declinedInvoice] = $this->chargedCase('tryAgainLater', 2500);
        ['case' => $neverWorks] = $this->chargedCase('neverWorks', 4000);
        ['case' => $noMethod, 'invoice' => $noMethodInvoice] = $this->donationCase(1000);
        $this->travel(2)->days();
        $this->ledgerRows->pay($declinedInvoice);
        $this->travel(3)->days();
        $this->close($neverWorks);
        $last = $this->after($first, 7);
        $this->travel(6)->days();
        $this->ledgerRows->pay($noMethodInvoice);
        $this->travel(4)->days();

        // Declined, paid two days on; never works, closed with 4000 owed; no method, paid after the period's end.
        $this->assertSame([
            ['Declined for now', 1, 1, 0, 0, 2500, 2500, '100.0%', '2', 0, 0],
            ['Card will never work', 1, 0, 1, 0, 4000, 0, '0.0%', null, 0, 4000],
            ['No saved method', 1, 0, 0, 1, 1000, 0, '0.0%', null, 1000, 0],
            ['All causes', 3, 1, 1, 1, 7500, 2500, '33.3%', '2', 1000, 4000],
        ], $this->table(RecoveryResultsReport::class, $first, $last));
        $this->assertSame(RecoveryCaseStanding::Recovered, $this->standing($noMethod), 'Now it is recovered.');
        $this->assertSame(RecoveryCaseStanding::Recovered, $this->standing($declined));

        $this->assertSame([['All causes', 0, 0, 0, 0, 0, 0, null, null, 0, 0]], $this->table(RecoveryResultsReport::class, $this->after($first, -9), $this->after($first, -1)), 'Where nothing failed the rate is empty.');
    }

    public function test_the_median_days_to_recover_is_the_middle_case_or_halfway_between_the_two_in_the_middle(): void
    {
        $first = $this->startAfresh();
        $invoices = [];
        foreach ([1000, 1100, 1200, 1300] as $amount) {
            $invoices[] = $this->donationCase($amount)['invoice'];
        }
        foreach ([1, 1, 3, 1] as $place => $days) {
            $this->travel($days)->days();
            $this->ledgerRows->pay($invoices[$place]);
        }
        $this->travel(2)->days();

        // Paid one, two, five and six days on.
        $this->assertSame('2', $this->table(RecoveryResultsReport::class, $first, $this->after($first, 5))[1][8], 'Three recovered: the middle one.');
        $this->assertSame('3.5', $this->table(RecoveryResultsReport::class, $first, $this->after($first, 6))[1][8], 'Four recovered: halfway between two and five.');
    }

    public function test_each_payment_is_put_to_the_last_step_before_it(): void
    {
        $first = $this->startAfresh();
        ['case' => $retried] = $this->chargedCase('tryAgainLater', 2500);
        ['case' => $contacted, 'invoice' => $contactedInvoice] = $this->donationCase(1000);
        ['case' => $messaged, 'invoice' => $messagedInvoice] = $this->donationCase(1100);
        ['case' => $unprompted, 'invoice' => $unpromptedInvoice] = $this->donationCase(1200);
        foreach (array_keys($this->company->methods) as $token) {
            $this->company->methodsNowEnd[$token] = 'succeeded';
        }

        $this->travel(1)->days();
        $this->recordMessage($contacted, 'first');
        $this->contact($messaged);
        $this->ledgerRows->pay($unpromptedInvoice);
        $this->travel(1)->days();
        $this->contact($contacted);
        $this->recordMessage($messaged, 'first');
        $this->recordMessage($unprompted, 'after');
        $this->travel(1)->days();
        $this->ledgerRows->pay($contactedInvoice);
        $this->ledgerRows->pay($messagedInvoice);
        $this->runRetries();
        $this->assertSame(RecoveryCaseStanding::Recovered, $this->standing($retried), 'The retry of day three paid it.');
        $this->travel(5)->days();

        $this->assertSame([
            ['Retry', 1, 2500],
            ['Contact', 1, 1000],
            ['Message', 1, 1100],
            ['None', 1, 1200],
        ], $this->table(RecoveryByStepReport::class, $first, $this->after($first, 4)));
        $this->assertSame([['Retry', 0, 0], ['Contact', 0, 0], ['Message', 0, 0], ['None', 0, 0]], $this->table(RecoveryByStepReport::class, $this->after($first, 5), $this->after($first, 5)), 'Nothing was recovered that day.');
    }

    public function test_the_open_cases_of_a_past_day_are_as_they_stood_at_its_end_the_oldest_due_first(): void
    {
        $first = $this->startAfresh();
        $older = $this->people->person();
        $newer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($older, [3000], InvoiceLineType::Donation, dueInDays: -4, forId: $this->unknownId()->value);
        $this->openCase($invoice, null);
        ['case' => $later, 'invoice' => $laterInvoice] = $this->donationCase(800, $newer);
        $this->travel(2)->days();
        $this->ledgerRows->pay($invoice, 1000);
        $this->ledgerRows->pay($laterInvoice);
        $second = $this->after($first, 2);

        $this->assertSame([
            [$older->display_name, $this->wordsOf($invoice), 'No saved method', 'Waiting on member', $first, 4, 3000, false],
            [$newer->display_name, $this->wordsOf($laterInvoice), 'No saved method', 'Waiting on member', $first, 0, 800, false],
        ], $this->listOf($first, [$older, $newer]));
        $this->assertSame([[$older->display_name, $this->wordsOf($invoice), 'No saved method', 'Waiting on member', $first, 6, 2000, false]], $this->listOf($second, [$older, $newer]), 'Two days on, the part paid is off and the case paid in full is not open.');
        $this->assertSame(RecoveryCaseStanding::Recovered, $this->standing($later));
    }

    public function test_a_case_closed_now_stood_open_before_it_was_closed(): void
    {
        $this->startAfresh();
        ['case' => $case] = $this->chargedCase('neverWorks', 4000);
        $this->travel(2)->days();
        $before = $this->app->make(MembershipDays::class)->now();
        $this->travel(1)->days();
        $this->close($case);
        $reader = $this->app->make(RecoveryReader::class);

        $this->assertSame(RecoveryCaseStanding::Ended, $this->standing($case));
        $this->assertSame(RecoveryCaseStanding::WaitingOnMember, $reader->standingFrom($reader->factsAt([$case], $before)[$case->id]), 'Before it was closed it waited on the member.');
        $this->assertSame(RecoveryCaseStanding::Ended, $reader->standingFrom($reader->factsAt([$case], $this->app->make(MembershipDays::class)->now())[$case->id]));
    }

    public function test_a_case_of_a_canceled_membership_whose_renewal_stays_unpaid_has_ended_today_on_its_page_and_in_each_report_and_was_open_before_the_cancel(): void
    {
        $first = $this->startAfresh();
        $membership = $this->fixture->inGoodStanding();
        $payer = $this->stored(Person::class)->whereKey($membership->payer_person_id)->sole();
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Renewal, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'A term', $this->ledgerRows->money(2500), new LineTerm($this->ledgerRows->day(21), $this->ledgerRows->day(50)))),
        ], $this->ledgerRows->day(0)));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $case = $this->openCase($invoice, null);
        $this->travel(1)->days();
        DB::transaction(static function () use ($membership): void {
            $membership->fill(['canceled_at' => CarbonImmutable::now()]);
            $membership->save();
        });
        $today = $this->app->make(MembershipDays::class)->today();

        // The membership is still good to its last day, and nothing more is charged.
        $this->assertSame(RecoveryCaseStanding::Ended, $this->standing($case), 'The case\'s page.');
        $this->assertSame([], $this->listOf($today, [$payer]), 'Not open today.');
        $this->assertSame(['All causes', 1, 0, 1, 0, 2500, 0, '0.0%', null, 0, 2500], array_last($this->table(RecoveryResultsReport::class, $first, $today)), 'Ended unpaid, and not at risk.');

        $this->assertSame([[$payer->display_name, $this->wordsOf($invoice), 'No saved method', 'Waiting on member', $first, 0, 2500, false]], $this->listOf($first, [$payer]), 'The day before the cancel it was open.');
        $this->assertSame(['All causes', 1, 0, 0, 1, 2500, 0, '0.0%', null, 2500, 0], array_last($this->table(RecoveryResultsReport::class, $first, $first)));

        // Paid, so the later months other tests read hold no case of a membership still owing.
        $this->ledgerRows->pay($invoice);
    }

    public function test_each_report_reads_its_cases_in_the_same_statements_for_two_cases_and_for_twelve(): void
    {
        $fewDays = $this->fixtureOf(0);
        $manyDays = $this->fixtureOf(10);
        $few = $this->statementsOfEach($fewDays);
        $many = $this->statementsOfEach($manyDays);

        $this->assertSame($few, $many);
    }

    public function test_a_caller_without_the_permission_that_lists_the_cases_is_refused_and_a_payer_whose_name_it_may_not_see_is_in_no_row(): void
    {
        $day = $this->startAfresh();
        $payer = $this->people->person();
        $this->donationCase(900, $payer);
        $this->travel(1)->days();
        [, $reportsAlone] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);
        [, $noNames] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyRecoveryCaseView]);
        [, $admin] = $this->signedIn(self::ADMIN);

        foreach (['recoveryCaseList' => ['on' => $day], 'recoveryResults' => ['from' => $day, 'to' => $day], 'recoveryByStep' => ['from' => $day, 'to' => $day]] as $key => $body) {
            $this->callOperation('POST', '/api/v1/reports/'.$key.'/runs', $body, $reportsAlone)
                ->assertStatus(403)->assertJsonPath('error.permission', Permission::MoneyRecoveryCaseView->value);
        }
        $seen = $this->callOperation('POST', '/api/v1/reports/recoveryCaseList/runs', ['on' => $day], $admin)->assertStatus(202);
        $this->assertAnswersAsDeclared($seen);
        $this->assertContains($payer->public_id, array_column((array) $seen->json('result.rows'), 'personId'));
        $hidden = $this->callOperation('POST', '/api/v1/reports/recoveryCaseList/runs', ['on' => $day], $noNames)->assertStatus(202);
        $this->assertNotContains($payer->public_id, array_column((array) $hidden->json('result.rows'), 'personId'), 'A payer whose name the caller may not see is in no row.');
        $this->assertStringNotContainsString($payer->display_name, (string) $hidden->getContent());
        $results = $this->callOperation('POST', '/api/v1/reports/recoveryResults/runs', ['from' => $day, 'to' => $day], $admin)->assertStatus(202);
        $this->assertSame([null], array_values(array_unique(array_column((array) $results->json('result.rows'), 'personId'))), 'Its rows name nobody.');
    }

    /**
     * Some cases opened on the first day of a month of their own: one charged that failed, one paid in
     * full the next day, and some more that stay open.
     *
     * @param  int  $more  How many more stay open.
     * @return array{0: string, 1: string} The first day and the day after it, `Y-m-d`.
     */
    private function fixtureOf(int $more): array
    {
        $first = $this->startAfresh();
        $this->chargedCase('neverWorks', 4000);
        $paid = $this->donationCase(1000)['invoice'];
        for ($made = 0; $made < $more; $made++) {
            $this->donationCase(500 + $made);
        }
        $this->travel(1)->days();
        $this->ledgerRows->pay($paid);
        $next = $this->after($first, 1);
        $this->travel(2)->days();

        return [$first, $next];
    }

    /**
     * How many statements each report's rows take for a fixture's cases, read at the day after its first
     * and read on its own today, with the clock moved back to where the fixture left it.
     *
     * @param  array{0: string, 1: string}  $days  The fixture's first day and the day after it, `Y-m-d`.
     * @return array<string, int> By each report and which day it was read at.
     */
    private function statementsOfEach(array $days): array
    {
        [$first, $next] = $days;
        $this->travelTo(CarbonImmutable::parse($first)->addDays(3)->setTime(12, 0));
        $today = $this->app->make(MembershipDays::class)->today();
        $counts = [];
        foreach ([RecoveryCaseListReport::class => true, RecoveryResultsReport::class => false, RecoveryByStepReport::class => false] as $report => $forADay) {
            foreach (['past' => $next, 'today' => $today] as $when => $to) {
                $counts[$report.' '.$when] = $this->statementsOf($report, $forADay ? $to : $first, $to);
            }
        }

        return $counts;
    }

    /**
     * How many statements a report's rows take over a period.
     *
     * @param  class-string<ReportDefinition>  $report  The report.
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     */
    private function statementsOf(string $report, string $from, string $to): int
    {
        $definition = $this->app->make($report);
        $this->assertInstanceOf(ReportDefinition::class, $definition);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $definition->rows($this->periodQuery($from, $to), 1000);

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    /**
     * A case of a charge that failed for a reason, opened now for a new payer.
     *
     * @param  string  $word  The reason the charge failed.
     * @param  int  $amount  The line's price, in minor units.
     * @return array{case: RecoveryCase, invoice: Invoice}
     */
    private function chargedCase(string $word, int $amount): array
    {
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($this->people->person(), $word, amount: $amount);

        return ['case' => $this->openCase($invoice, $charge), 'invoice' => $invoice];
    }

    /**
     * A case of a donation a payer with no saved method owes, opened now.
     *
     * @param  int  $amount  The donation, in minor units.
     * @param  ?Person  $payer  The payer; a new person when null.
     * @return array{case: RecoveryCase, invoice: Invoice}
     */
    private function donationCase(int $amount, ?Person $payer = null): array
    {
        $invoice = $this->ledgerRows->invoice($payer ?? $this->people->person(), [$amount], InvoiceLineType::Donation, forId: $this->unknownId()->value);

        return ['case' => $this->openCase($invoice, null), 'invoice' => $invoice];
    }

    /**
     * An admin closes a case, with a reason.
     *
     * @param  RecoveryCase  $case  The case.
     */
    private function close(RecoveryCase $case): void
    {
        $closed = DB::transaction(fn (): mixed => $this->app->make(RecoveryClosures::class)->close($case, ActedBy::person($this->people->person()), 'Moved away.'));
        $this->assertInstanceOf(RecoveryClosure::class, $closed);
    }

    /**
     * An admin logs a personal contact on a case.
     *
     * @param  RecoveryCase  $case  The case.
     */
    private function contact(RecoveryCase $case): void
    {
        DB::transaction(fn (): mixed => $this->app->make(RecoveryCaseNotes::class)->add($case, ActedBy::person($this->people->person()), 'Called the payer.', true));
    }

    /**
     * A message about a case recorded as sent to its payer now.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  string  $origin  What tells this message from another of the same case.
     */
    private function recordMessage(RecoveryCase $case, string $origin): void
    {
        $recipient = Recipient::person($this->app->make(RecoveryReader::class)->payerOf($case));
        $this->actors->actingAs(FakeActorContext::job('queuedJob:test'), fn (): mixed => $this->app->make(MessageRecords::class)->record(
            RecoveryNotices::PAYMENT_PROBLEM,
            $recipient,
            Channel::Email,
            new Destination('payer@example.org', null, null),
            ['name' => 'Sample Person', 'caseId' => $case->public_id],
            MessageDelivery::dedupeKey($case->public_id.'.'.$origin, RecoveryNotices::PAYMENT_PROBLEM, $recipient, Channel::Email),
        ));
    }

    /**
     * What the first line of an invoice says.
     *
     * @param  Invoice  $invoice  The invoice.
     */
    private function wordsOf(Invoice $invoice): string
    {
        return $this->app->make(LedgerReader::class)->linesOf($invoice)[0]->words;
    }

    /**
     * The rows of the open cases at a day's end that are about some payers, each cell as it is, an amount
     * in minor units in place of its money.
     *
     * @param  string  $day  The day.
     * @param  list<Person>  $payers  The payers.
     * @return list<list<string|int|bool|null>>
     */
    private function listOf(string $day, array $payers): array
    {
        $ids = array_map(static fn (Person $payer): string => $payer->public_id, $payers);
        $rows = array_filter($this->app->make(RecoveryCaseListReport::class)->rows($this->periodQuery($day, $day), 100000), static fn (ReportRowValues $row): bool => in_array($row->personId?->value, $ids, true));

        return array_values(array_map(static fn (ReportRowValues $row): array => array_values(array_map(static fn (mixed $cell): mixed => $cell instanceof Money ? $cell->amount : $cell, $row->cells)), $rows));
    }

    /**
     * A report's rows over a period, each cell as it is, an amount in minor units in place of its money.
     *
     * @param  class-string<ReportDefinition>  $report  The report.
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     * @return list<list<string|int|bool|null>>
     */
    private function table(string $report, string $from, string $to): array
    {
        $definition = $this->app->make($report);
        $this->assertInstanceOf(ReportDefinition::class, $definition);

        return array_map(static fn (ReportRowValues $row): array => array_values(array_map(static fn (mixed $cell): mixed => $cell instanceof Money ? $cell->amount : $cell, $row->cells)), $definition->rows($this->periodQuery($from, $to), 1000));
    }

    /**
     * A query of a period, read at its last day's end.
     *
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     */
    private function periodQuery(string $from, string $to): ReportQuery
    {
        return new ReportQuery($from, $to, $this->app->make(MembershipDays::class)->momentOf($to));
    }

    /**
     * A day some days after another.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  int  $days  How many days on; below nothing for before.
     */
    private function after(string $day, int $days): string
    {
        return CarbonImmutable::parse($day)->addDays($days)->format('Y-m-d');
    }

    /**
     * Move the clock to the tenth of a month years ago, at noon, in a month no other test of the run
     * started in, so the days a test reads hold only what it wrote.
     *
     * @return string The day it is then, `Y-m-d`.
     */
    private function startAfresh(): string
    {
        do {
            $moment = CarbonImmutable::now()->subDays(random_int(3650, 9000))->setDay(10)->setTime(12, 0);
        } while (! $this->claim($moment->format('Y-m')));
        $this->travelTo($moment);

        return $this->app->make(MembershipDays::class)->today();
    }

    /**
     * Claim a month for a test, where no other test of the run claimed one within two months of it, since
     * a test may write in the two months after its own.
     *
     * @param  string  $month  The month, `Y-m`.
     * @return bool Whether it was claimed.
     */
    private function claim(string $month): bool
    {
        $index = static fn (string $one): int => 12 * (int) substr($one, 0, 4) + (int) substr($one, 5, 2);
        foreach (self::$months as $used) {
            if (abs($index($used) - $index($month)) <= 2) {
                return false;
            }
        }
        self::$months[] = $month;

        return true;
    }
}
