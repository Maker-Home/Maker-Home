<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Contracts\People\PersonRepository;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\InstructorPay\PersonEarningType;
use App\Models\InstructorPay\PersonEarning;
use App\Models\InstructorPay\PersonEarningApproval;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Reports\ReportDefinitions;
use App\Support\ActedBy;
use App\Support\Memberships\Money;
use App\Support\Permissions\RoleDefinition;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;

/**
 * The treasurer's reports on instructor pay, each worked out by hand from a known set of classes, lines, approvals and
 * payments, for a past day as it stood then, and run in a number of statements that does not grow with the classes (INS-8, REP-1,
 * REP-2, REP-7).
 *
 * The tests marked slow are out of the default run: `mh test phpunit integration --group slow`.
 */
final class InstructorPayReportsTest extends PersonPaymentsTestCase
{
    /** The five reports. */
    private const array KEYS = ['instructorPayOwed', 'instructorActivity', 'classPay', 'instructorPaidInYear', 'instructorPayToCheck'];

    /** The reports run over a period. */
    private const array PERIODS = ['instructorActivity', 'classPay', 'instructorPaidInYear'];

    public function test_owed_now_lists_each_class_owed_and_a_past_day_keeps_a_payment_recorded_later(): void
    {
        $teacher = $this->people->withSignIn();
        [$first, $firstLine] = $this->taughtLine($teacher, 5000);
        [$second] = $this->taughtLine($teacher, 3000);
        $this->taughtLine($teacher, 2000, false);
        $this->later(5);
        $firstDay = $this->today();
        $this->assertSame($this->sorted([$this->nameOf($first) => 5000, $this->nameOf($second) => 3000]), $this->owedTo($teacher, $firstDay), 'A line waiting for approval is not owed.');
        $this->assertSame($this->day($first->starts_at), $this->cellsOf('instructorPayOwed', $firstDay, $firstDay, [$teacher])[0]['classDate']);
        $this->approvedReimbursementOfNoClass($teacher, 1200);
        $this->assertSame($this->sorted(['' => 1200, $this->nameOf($first) => 5000, $this->nameOf($second) => 3000]), $this->owedTo($teacher, $firstDay), 'A reimbursement naming no class is owed, with no class.');

        $this->later(1);
        [, $as] = $this->treasurer();
        $paymentId = (string) $this->record($teacher, [$firstLine], $as, ['paidOn' => $firstDay])->assertStatus(201)->json('id');
        $before = $this->ownTotal($this->today());

        $this->assertSame($this->sorted(['' => 1200, $this->nameOf($first) => 5000, $this->nameOf($second) => 3000]), $this->owedTo($teacher, $firstDay), 'Recorded after that day ended, so it was owed then.');
        $this->assertSame($this->sorted(['' => 1200, $this->nameOf($second) => 3000]), $this->owedTo($teacher, $this->today()));

        $this->voidPayment($paymentId, $as)->assertStatus(201);
        $this->assertSame($this->sorted(['' => 1200, $this->nameOf($first) => 5000, $this->nameOf($second) => 3000]), $this->owedTo($teacher, $this->today()), 'A voided payment\'s lines are owed again.');
        $this->assertSame(5000, $this->ownTotal($this->today()) - $before, 'The total, in its currency, moves by the line.');
    }

    #[Group('slow')]
    public function test_instructor_activity_gives_each_class_its_people_fees_and_lines_by_status_at_the_periods_end(): void
    {
        $session = $this->membersClass(price: 2500, days: 3);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $this->arrange($session, ['type' => 'feePercent', 'percent' => 100, 'materialsFeeCounts' => false]);
        $seat = $this->paidSeat($session);
        $this->checkedIn($session, $seat);
        $this->submitLast($session, $teacher);
        [$timed, [$timer]] = $this->taughtClass();
        $this->arrange($timed, ['type' => 'hourly', 'amount' => $this->amount(3600), 'hours' => 'taught']);
        $this->submitLast($timed, $timer);
        $this->later(5);
        $from = $this->submittedOn($session);
        $line = $this->earningsOf($session)[$teacher->id][0];

        $row = $this->cellsOf('instructorActivity', $from, $this->today(), [$teacher])[0];
        $this->assertSame([
            'instructor' => $teacher->display_name, 'class' => $this->nameOf($session), 'arrangement' => 'feePercent',
            'hoursScheduled' => '2.00', 'hoursTaught' => null, 'registered' => 1, 'showedUp' => 1, 'passed' => $this->completed($session),
        ], ApiTestCase::withoutTags(array_slice($row, 0, 8)));
        $this->assertSame([2500, 2500, 0, 0, 0], $this->amounts($row, ['feesCollected', 'earned', 'approved', 'paid', 'owed']));
        $this->assertSame(['hourly', '2.00'], [$this->cellsOf('instructorActivity', $from, $this->today(), [$timer])[0]['arrangement'], $this->cellsOf('instructorActivity', $from, $this->today(), [$timer])[0]['hoursTaught']], 'A class paid by the hours taught gives them; none was pressed, so the scheduled hours stand.');

        $this->later(1);
        $this->approveLine($line);
        $this->assertSame([2500, 2500, 0, 2500], $this->amounts($this->cellsOf('instructorActivity', $from, $this->today(), [$teacher])[0], ['earned', 'approved', 'paid', 'owed']));
        [, $as] = $this->treasurer();
        $this->record($teacher, [$line], $as)->assertStatus(201);
        $this->assertSame([2500, 2500, 2500, 0], $this->amounts($this->cellsOf('instructorActivity', $from, $this->today(), [$teacher])[0], ['earned', 'approved', 'paid', 'owed']));
        $this->assertSame([2500, 0, 0, 0], $this->amounts($this->cellsOf('instructorActivity', $from, $this->yesterday(), [$teacher])[0], ['earned', 'approved', 'paid', 'owed']), 'A period that ended before the approval gives the line as waiting.');
    }

    #[Group('slow')]
    public function test_class_pay_gives_what_a_class_took_in_and_left_and_a_refund_after_submission_moves_both(): void
    {
        [$session, $teacher, $seat] = $this->feeClass();
        $this->later(5);
        $from = $this->submittedOn($session);
        $program = $this->programOf($session)->name;
        $this->assertSame(['class' => $this->nameOf($session), 'program' => $program, 'tookIn' => 2500, 'earned' => 2500, 'reimbursed' => 0, 'left' => 0], ApiTestCase::withoutTags($this->classPayOf($session, $from, $this->today())));

        $this->later(1);
        $this->refund($this->paymentOf($seat), 1000);
        $this->assertSame(['class' => $this->nameOf($session), 'program' => $program, 'tookIn' => 1500, 'earned' => 2500, 'reimbursed' => 0, 'left' => -1000], ApiTestCase::withoutTags($this->classPayOf($session, $from, $this->today())));
        $this->assertSame(2500, $this->classPayOf($session, $from, $this->yesterday())['tookIn'], 'A period that ended before the refund keeps what was paid then.');
        $this->assertSame([$teacher->id => 2500], $this->totalsOf($session));
    }

    public function test_paid_in_a_year_counts_payments_by_their_day_paid_and_leaves_out_another_year(): void
    {
        $teacher = $this->people->withSignIn();
        [, $first] = $this->taughtLine($teacher, 5000);
        [, $second] = $this->taughtLine($teacher, 3000);
        [, $third] = $this->taughtLine($teacher, 2000);
        $this->later(5);
        $year = substr($this->today(), 0, 4);
        [, $as] = $this->treasurer();
        $this->record($teacher, [$first], $as, ['paidOn' => $year.'-01-01'])->assertStatus(201);
        $this->record($teacher, [$second], $as)->assertStatus(201);
        $this->record($teacher, [$third], $as, ['paidOn' => ((int) $year - 1).'-12-31'])->assertStatus(201);

        $rows = $this->cellsOf('instructorPaidInYear', $year.'-01-01', $this->today(), [$teacher]);
        $this->assertCount(1, $rows);
        $this->assertSame([$teacher->legal_name, $this->app->make(PersonRepository::class)->getEmail($teacher)?->value, 2, 8000], [$rows[0]['legalName'], $rows[0]['email'], $rows[0]['payments'], $this->amounts($rows[0], ['totalPaid'])[0]], 'The payment of the year before is left out.');
    }

    #[Group('slow')]
    public function test_to_look_at_gives_classes_with_no_arrangement_classes_without_times_and_lines_waiting_too_long(): void
    {
        [$unset, [$unsetTeacher]] = $this->taughtClass();
        $this->submitLast($unset, $unsetTeacher);
        $upcoming = $this->aClass(30);
        $this->teach($upcoming, [$this->people->withSignIn()]);
        [$timed, [$timer]] = $this->taughtClass();
        $this->arrange($timed, ['type' => 'hourly', 'amount' => $this->amount(3600), 'hours' => 'taught']);
        $this->submitLast($timed, $timer);
        $waiter = $this->people->withSignIn();
        [$waiting] = $this->taughtLine($waiter, 5000, false);
        $publishedOn = $this->day($this->fresh($upcoming)->published_at ?? now());
        $this->travelTo($this->fresh($waiting)->attendance_submitted_at?->addDays(13) ?? now());

        $rows = $this->checkRows([$unset, $upcoming, $timed, $waiting], [$timer, $waiter]);
        $this->assertSame([
            ['noArrangement', $this->nameOf($upcoming), null, null, $publishedOn],
            ['noArrangement', $this->nameOf($unset), null, null, $this->submittedOn($unset)],
            ['timeNotRecorded', $this->nameOf($timed), $this->day($timed->starts_at), $timer->display_name, $this->day($timed->ends_at)],
        ], $rows, 'A line that has waited thirteen days is not listed.');

        $this->later(2);
        $waitingLong = array_values(array_filter($this->checkRows([$waiting], [$waiter]), static fn (array $row): bool => $row[0] === 'waitingLong'));
        $this->assertSame([['waitingLong', $this->nameOf($waiting), null, $waiter->display_name, $this->submittedOn($waiting)]], $waitingLong);
        $this->assertSame([], $this->checkRows([$waiting], [$waiter], ['waitingDays' => '30']));
    }

    public function test_owed_now_nets_a_correction_below_nothing_made_after_a_payment(): void
    {
        $teacher = $this->people->withSignIn();
        [$first, $line] = $this->taughtLine($teacher, 5000);
        [$second] = $this->taughtLine($teacher, 3000);
        $this->later(5);
        [, $as] = $this->treasurer();
        $this->record($teacher, [$line], $as)->assertStatus(201);
        $this->setTo($line, 4000, $as)->assertStatus(201);
        foreach ($this->earningsOf($first)[$teacher->id] as $correction) {
            if ($correction->id !== $line->id && $this->readLine($correction)['status'] === 'waiting') {
                $this->approveLine($correction);
            }
        }

        $this->assertSame($this->sorted([$this->nameOf($first) => -1000, $this->nameOf($second) => 3000]), $this->owedTo($teacher, $this->today()), 'The correction after the payment is owed back, below nothing.');
    }

    public function test_a_line_in_a_second_currency_is_given_and_totaled_apart(): void
    {
        $teacher = $this->people->withSignIn();
        [$session, $line] = $this->taughtLine($teacher, 5000);
        $this->later(5);
        $other = $this->foreignLine($session, $line);
        $from = $this->submittedOn($session);

        $owed = $this->cellsOf('instructorPayOwed', $this->today(), $this->today(), [$teacher]);
        $this->assertEqualsCanonicalizing([[5000, $line->currency], [500, $other->currency]], array_map(static fn (array $cells): array => [$cells['amount']->amount, $cells['amount']->currency], $owed));
        $totals = $this->definition('instructorPayOwed')->moneyTotals($this->reportQuery($this->today(), $this->today()))['amount'];
        $this->assertSame(array_values(array_unique(array_map(static fn (Money $total): string => $total->currency, $totals))), array_map(static fn (Money $total): string => $total->currency, $totals), 'Each currency once.');
        $this->assertContains($other->currency, array_map(static fn (Money $total): string => $total->currency, $totals));
        $this->assertCount(2, $this->cellsOf('instructorActivity', $from, $this->today(), [$teacher]), 'A row in each currency.');
        $this->assertSame([null, null], [$this->classPayRow($session, $from, $this->today())['earned'], $this->classPayRow($session, $from, $this->today())['left']], 'What was earned and left is not added across currencies.');
    }

    public function test_by_year_counts_a_payment_recorded_after_the_period_and_leaves_out_one_voided_since(): void
    {
        $teacher = $this->people->withSignIn();
        [, $late] = $this->taughtLine($teacher, 5000);
        [, $voided] = $this->taughtLine($teacher, 3000);
        [, $kept] = $this->taughtLine($teacher, 2000);
        $this->later(5);
        $from = $this->day(now()->subDays(4));
        $to = $this->yesterday();
        [, $as] = $this->treasurer();
        $this->record($teacher, [$kept], $as, ['paidOn' => $to])->assertStatus(201);
        $voidedId = (string) $this->record($teacher, [$voided], $as, ['paidOn' => $to])->assertStatus(201)->json('id');
        $this->later(1);
        [, $as] = $this->treasurer();
        $this->record($teacher, [$late], $as, ['paidOn' => $to])->assertStatus(201);
        $this->voidPayment($voidedId, $as)->assertStatus(201);

        $rows = $this->cellsOf('instructorPaidInYear', $from, $to, [$teacher]);
        $this->assertSame([2, 7000], [$rows[0]['payments'], $this->amounts($rows[0], ['totalPaid'])[0]], 'Recorded after the period ended and dated in it, it counts; voided after it, it does not.');
    }

    #[Group('slow')]
    public function test_a_key_given_the_permission_runs_each_report_and_is_given_every_instructor(): void
    {
        $teacher = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher, 5000);
        $other = $this->people->withSignIn();
        $this->taughtLine($other, 3000);
        $this->later(5);
        [, $as] = $this->treasurer();
        $this->record($teacher, [$line], $as)->assertStatus(201);
        $key = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportRunExportPersonalData, Permission::MoneyPersonEarningView, Permission::MoneyPersonPaymentView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MoneyAccountView]);

        foreach (self::KEYS as $report) {
            $this->callOperationFromRead('POST', '/api/v1/reports/'.$report.'/runs', $this->runBody($report), $key)->assertStatus(202);
        }
        $owed = $this->callOperationFromRead('POST', '/api/v1/reports/instructorPayOwed/runs', $this->runBody('instructorPayOwed'), $key)->assertStatus(202);
        $this->assertContains($other->public_id, array_column((array) $owed->json('result.rows'), 'personId'));
        $paid = $this->callOperationFromRead('POST', '/api/v1/reports/instructorPaidInYear/runs', $this->runBody('instructorPaidInYear'), $key)->assertStatus(202);
        $this->assertContains($teacher->public_id, array_column((array) $paid->json('result.rows'), 'personId'));
    }

    #[Group('slow')]
    public function test_an_instructor_with_only_their_own_runs_activity_and_by_year_and_is_given_their_own_rows_and_no_totals(): void
    {
        $teacher = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher, 5000);
        $other = $this->people->withSignIn();
        [, $otherLine] = $this->taughtLine($other, 3000);
        $this->later(5);
        [, $as] = $this->treasurer();
        $this->record($teacher, [$line], $as)->assertStatus(201);
        $this->record($other, [$otherLine], $as)->assertStatus(201);
        [, $own] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView], person: $teacher);

        foreach (['instructorActivity' => 'earned', 'instructorPaidInYear' => 'totalPaid'] as $report => $column) {
            $given = $this->callOperationFromRead('POST', '/api/v1/reports/'.$report.'/runs', $this->runBody($report), $own)->assertStatus(202);
            $this->assertSame([$teacher->public_id], array_values(array_unique(array_column((array) $given->json('result.rows'), 'personId'))), $report);
            $this->assertStringNotContainsString($other->display_name, (string) $given->getContent(), $report);
            $this->assertSame([], array_values(array_filter((array) $given->json('result.totals'), static fn (array $total): bool => $total['column'] === $column)), 'A total over rows not given is held back: '.$report);
        }
    }

    #[Group('slow')]
    public function test_the_reports_about_classes_are_kept_from_a_caller_with_only_their_own_in_the_catalogue_views_schedules_and_runs(): void
    {
        $teacher = $this->people->withSignIn();
        $this->taughtLine($teacher, 5000);
        $this->later(5);
        $scheduleRole = $this->emptyRole();
        [, $own] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView, Permission::ReportsReportRunExportPersonalData], person: $teacher);

        $listed = array_column((array) $this->callOperation('GET', '/api/v1/reports?limit=200', null, $own)->assertStatus(200)->json('items'), 'key');
        $this->assertContains('instructorPayOwed', $listed);
        foreach (['classPay', 'instructorPayToCheck'] as $report) {
            $this->assertNotContains($report, $listed, 'Left out, as a report whose permission the caller lacks is.');
            $this->callOperation('GET', '/api/v1/reports/'.$report, null, $own)->assertStatus(403)->assertJsonPath('error.permission', Permission::MoneyPersonEarningView->value);
            $this->callOperationFromRead('POST', '/api/v1/savedViews', ['reportKey' => $report, 'name' => 'Mine'], [...$own, 'Idempotency-Key' => self::idempotencyKey()])
                ->assertStatus(403)->assertJsonPath('error.permission', Permission::MoneyPersonEarningView->value);
            $this->callOperationFromRead('POST', '/api/v1/reportSchedules', ['reportKey' => $report, 'frequency' => 'weekly', 'roleId' => $scheduleRole], [...$own, 'Idempotency-Key' => self::idempotencyKey()])
                ->assertStatus(403)->assertJsonPath('error.permission', Permission::MoneyPersonEarningView->value);
        }

        [$treasurer, $as] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportRunExportPersonalData, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $grants = $this->app->make(RoleGrantService::class);
        $before = $this->stored(RoleGrant::class)->where('person_id', $treasurer->id)->pluck('id')->all();
        $this->grantPermissionsTo($treasurer, [Permission::MoneyPersonEarningView, Permission::MoneyPersonPaymentView]);
        $runId = (string) $this->callOperationFromRead('POST', '/api/v1/reports/classPay/runs', $this->runBody('classPay'), $as)->assertStatus(202)->json('id');
        foreach ($this->stored(RoleGrant::class)->where('person_id', $treasurer->id)->whereNotIn('id', $before)->get()->all() as $grant) {
            $this->assertTrue($grants->end($grant, ActedBy::system()));
        }
        $this->callOperation('GET', '/api/v1/reportRuns/'.$runId, null, $as)->assertStatus(403)->assertJsonPath('error.permission', Permission::MoneyPersonEarningView->value);
    }

    #[Group('slow')]
    public function test_each_report_is_refused_without_the_permission_and_an_instructor_is_given_only_their_own(): void
    {
        $teacher = $this->people->withSignIn();
        $this->taughtLine($teacher, 5000);
        $other = $this->people->withSignIn();
        $this->taughtLine($other, 3000);
        $this->later(5);

        $without = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportRunExportPersonalData, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        foreach (self::KEYS as $key) {
            $asked = $key === 'instructorPaidInYear' ? Permission::MoneyPersonPaymentView : Permission::MoneyPersonEarningView;
            $this->callOperationFromRead('POST', '/api/v1/reports/'.$key.'/runs', $this->runBody($key), $without)
                ->assertStatus(403)->assertJsonPath('error.permission', $asked->value);
        }

        [, $own] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView], person: $teacher);
        $given = $this->callOperationFromRead('POST', '/api/v1/reports/instructorPayOwed/runs', $this->runBody('instructorPayOwed'), $own)->assertStatus(202);
        $this->assertSame([$teacher->public_id], array_values(array_unique(array_column((array) $given->json('result.rows'), 'personId'))), 'Only their own rows.');
        $this->assertStringNotContainsString($other->display_name, (string) $given->getContent());
        foreach (['classPay', 'instructorPayToCheck'] as $key) {
            $this->callOperationFromRead('POST', '/api/v1/reports/'.$key.'/runs', $this->runBody($key), $own)
                ->assertStatus(403)->assertJsonPath('error.permission', Permission::MoneyPersonEarningView->value);
        }
    }

    #[Group('slow')]
    public function test_each_report_passes_its_catalogue_check_and_runs_through_the_engine(): void
    {
        $teacher = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher, 5000);
        $this->later(5);
        [, $as] = $this->treasurer();
        $this->record($teacher, [$line], $as)->assertStatus(201);
        $definitions = $this->app->make(ReportDefinitions::class);
        [, $reader] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportRunExportPersonalData, Permission::MoneyPersonEarningView, Permission::MoneyPersonPaymentView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);

        foreach (self::KEYS as $key) {
            $this->assertInstanceOf(ReportDefinition::class, $definitions->find($key), $key);
            $run = $this->callOperationFromRead('POST', '/api/v1/reports/'.$key.'/runs', $this->runBody($key), $reader)->assertStatus(202);
            $this->assertRespondsAsDeclared($run);
            $this->assertStringContainsString('no-store', (string) $run->headers->get('Cache-Control'), $key);
        }
    }

    #[Group('slow')]
    public function test_the_statements_of_each_run_do_not_grow_with_the_classes(): void
    {
        $this->someOfEach();
        $this->later(5);
        $first = $this->statementsOfRuns();
        $this->someOfEach();
        $this->someOfEach();
        $this->later(5);

        $this->assertSame($first, $this->statementsOfRuns());
    }

    /**
     * The row Class pay gives a class, as given.
     *
     * @param  Session  $session  The class.
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     * @return array<string, mixed>
     */
    private function classPayRow(Session $session, string $from, string $to): array
    {
        $name = $this->nameOf($session);
        foreach ($this->rowsOf('classPay', $from, $to) as $row) {
            if ($row->cells['class'] === $name) {
                return $row->cells;
            }
        }

        return [];
    }

    /**
     * An approved correction of the instructor's class in another currency than the line's, written past
     * the part's writer, which never makes one.
     *
     * @param  Session  $session  The class.
     * @param  PersonEarning  $line  The instructor's line of it.
     */
    private function foreignLine(Session $session, PersonEarning $line): PersonEarning
    {
        [$treasurer] = $this->treasurer();

        return DB::transaction(static function () use ($session, $line, $treasurer): PersonEarning {
            $other = new PersonEarning(['person_id' => $line->person_id, 'session_id' => $session->id, 'type' => PersonEarningType::Correction, 'amount' => 500, 'currency' => $line->currency === 'EUR' ? 'USD' : 'EUR', 'corrects_earning_id' => $line->id, 'reason' => 'A sample bonus.', 'made_by_person_id' => $treasurer->id, 'worked_out' => false]);
            $other->save();
            new PersonEarningApproval(['person_earning_id' => $other->id, 'approved_by_person_id' => $treasurer->id])->save();

            return $other;
        });
    }

    /**
     * An approved reimbursement line of the instructor's whose request names no class.
     *
     * @param  Person  $teacher  The instructor.
     * @param  int  $amount  Its amount, in the organization's currency.
     */
    private function approvedReimbursementOfNoClass(Person $teacher, int $amount): void
    {
        [$treasurer] = $this->treasurer();
        DB::transaction(static function () use ($teacher, $amount, $treasurer): void {
            $line = new PersonEarning(['person_id' => $teacher->id, 'session_id' => null, 'type' => PersonEarningType::Reimbursement, 'amount' => $amount, 'currency' => 'USD', 'made_by_person_id' => $treasurer->id, 'worked_out' => false]);
            $line->save();
            new PersonEarningApproval(['person_earning_id' => $line->id, 'approved_by_person_id' => $treasurer->id])->save();
        });
    }

    /**
     * A role of the test's own that gives nothing and that nobody holds, for a schedule to go to.
     *
     * @return string Its public id.
     */
    private function emptyRole(): string
    {
        return $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->ids->next()->value, []))->public_id;
    }

    /**
     * Owed now's amounts by class, in the order the helper reads them.
     *
     * @param  array<string, int>  $owed  The amounts by class.
     * @return array<string, int>
     */
    private function sorted(array $owed): array
    {
        ksort($owed);

        return $owed;
    }

    /**
     * A key made through the operation by an admin who holds what it is given and may give it: it holds
     * exactly the permissions it is given.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that names it.
     */
    private function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, ...$permissions]);
        $key = $this->callOperationFromRead('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }

    /**
     * Move the clock some days on, and stop it there.
     *
     * @param  int  $days  How many days.
     */
    private function later(int $days): void
    {
        $this->travelTo(now()->addDays($days));
    }

    /**
     * The day before today.
     */
    private function yesterday(): string
    {
        return $this->day(now()->subDay());
    }

    /**
     * The day a moment falls on.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    private function day(\DateTimeInterface $moment): string
    {
        return $this->days()->dayOf($moment);
    }

    /**
     * The day a session's attendance was submitted.
     *
     * @param  Session  $session  The class.
     */
    private function submittedOn(Session $session): string
    {
        return $this->day($this->fresh($session)->attendance_submitted_at ?? throw new \LogicException('Not submitted.'));
    }

    /**
     * The name a report gives a class: its program's, which is its own in these tests.
     *
     * @param  Session  $session  The class.
     */
    private function nameOf(Session $session): string
    {
        return $this->fresh($session)->title ?? $this->programOf($session)->name;
    }

    /**
     * How many people's registrations for a class are marked completed.
     *
     * @param  Session  $session  The class.
     */
    private function completed(Session $session): int
    {
        return $this->stored(Registration::class)->where('session_id', $session->id)->whereNotNull('completed_at')->count();
    }

    /**
     * What Owed now gives an instructor on a day, by class.
     *
     * @param  Person  $teacher  The instructor.
     * @param  string  $day  The day.
     * @return array<string, int>
     */
    private function owedTo(Person $teacher, string $day): array
    {
        $owed = [];
        foreach ($this->cellsOf('instructorPayOwed', $day, $day, [$teacher]) as $cells) {
            $owed[(string) $cells['class']] = $this->amounts($cells, ['amount'])[0];
        }
        ksort($owed);

        return $owed;
    }

    /**
     * Owed now's total on a day in the organization's currency, over every row.
     *
     * @param  string  $day  The day.
     */
    private function ownTotal(string $day): int
    {
        $definition = $this->definition('instructorPayOwed');
        $currency = $this->money(0)->currency;
        foreach ($definition->moneyTotals($this->reportQuery($day, $day))['amount'] ?? [] as $total) {
            if ($total->currency === $currency) {
                return $total->amount;
            }
        }

        return 0;
    }

    /**
     * The row Class pay gives a class, its money as amounts.
     *
     * @param  Session  $session  The class.
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     * @return array<string, mixed>
     */
    private function classPayOf(Session $session, string $from, string $to): array
    {
        $name = $this->nameOf($session);
        foreach ($this->rowsOf('classPay', $from, $to) as $row) {
            if ($row->cells['class'] === $name) {
                return [...$row->cells, ...array_combine(['tookIn', 'earned', 'reimbursed', 'left'], $this->amounts($row->cells, ['tookIn', 'earned', 'reimbursed', 'left']))];
            }
        }

        return [];
    }

    /**
     * To look at's rows about some classes or some instructors, each as its five cells.
     *
     * @param  list<Session>  $sessions  The classes.
     * @param  list<Person>  $people  The instructors.
     * @param  array<string, string>  $parameters  Its parameters.
     * @return list<list<mixed>>
     */
    private function checkRows(array $sessions, array $people, array $parameters = []): array
    {
        $names = array_map(fn (Session $session): string => $this->nameOf($session), $sessions);
        $ids = array_map(static fn (Person $person): string => $person->public_id, $people);
        $rows = [];
        foreach ($this->rowsOf('instructorPayToCheck', $this->today(), $this->today(), $parameters) as $row) {
            $person = $row->personId?->value;
            if (($person === null && in_array($row->cells['class'], $names, true)) || in_array($person, $ids, true)) {
                $rows[] = [$row->cells['type'], $row->cells['class'], $row->cells['classDate'], $row->cells['instructor'], $row->cells['since']];
            }
        }

        return $rows;
    }

    /**
     * The cells of a report's rows about some people.
     *
     * @param  string  $key  The report.
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     * @param  list<Person>  $people  The people.
     * @param  ?\DateTimeImmutable  $at  The moment; null for the last day's.
     * @return list<array<string, mixed>>
     */
    private function cellsOf(string $key, string $from, string $to, array $people, ?\DateTimeImmutable $at = null): array
    {
        $ids = array_map(static fn (Person $person): string => $person->public_id, $people);

        return array_values(array_map(static fn (ReportRowValues $row): array => $row->cells, array_filter($this->rowsOf($key, $from, $to, [], $at), static fn (ReportRowValues $row): bool => in_array($row->personId?->value, $ids, true))));
    }

    /**
     * Some money cells as their amounts, each checked to be in the organization's currency.
     *
     * @param  array<string, mixed>  $cells  The cells.
     * @param  list<string>  $columns  The columns.
     * @return list<int>
     */
    private function amounts(array $cells, array $columns): array
    {
        $amounts = [];
        foreach ($columns as $column) {
            $money = $cells[$column] ?? null;
            $this->assertInstanceOf(Money::class, $money, $column);
            $this->assertSame($this->money(0)->currency, $money->currency);
            $amounts[] = $money->amount;
        }

        return $amounts;
    }

    /**
     * A report's rows, from its definition.
     *
     * @param  string  $key  The report.
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     * @param  array<string, string>  $parameters  Its parameters.
     * @param  ?\DateTimeImmutable  $at  The moment; null for the last day's.
     * @return list<ReportRowValues>
     */
    private function rowsOf(string $key, string $from, string $to, array $parameters = [], ?\DateTimeImmutable $at = null): array
    {
        return $this->definition($key)->rows($this->reportQuery($from, $to, $parameters, $at), 10000);
    }

    /**
     * A query of days.
     *
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     * @param  array<string, string>  $parameters  Its parameters.
     * @param  ?\DateTimeImmutable  $at  The moment; null for the last day's.
     */
    private function reportQuery(string $from, string $to, array $parameters = [], ?\DateTimeImmutable $at = null): ReportQuery
    {
        return new ReportQuery($from, $to, $at ?? $this->days()->momentOf($to), $parameters);
    }

    /**
     * A report's definition.
     *
     * @param  string  $key  Its key.
     */
    private function definition(string $key): ReportDefinition
    {
        $definition = $this->app->make(ReportDefinitions::class)->find($key);
        $this->assertNotNull($definition, $key);

        return $definition;
    }

    /**
     * What a run of a report is sent: today, or the days of the month so far.
     *
     * @param  string  $key  The report.
     * @return array<string, string>
     */
    private function runBody(string $key): array
    {
        return in_array($key, self::PERIODS, true) ? ['from' => $this->day(now()->subDays(20)), 'to' => $this->today()] : ['on' => $this->today()];
    }

    /**
     * One of each thing the reports read, some days ahead: a class paid a share of its fees with a seat
     * paid and checked in, its line approved and paid; a class paid by the hours taught, its line
     * waiting; a class submitted with no arrangement; and a class yet to be held with none.
     */
    private function someOfEach(): void
    {
        $session = $this->membersClass(price: 2500, days: 3);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $this->arrange($session, ['type' => 'feePercent', 'percent' => 100, 'materialsFeeCounts' => false]);
        $seat = $this->paidSeat($session);
        $this->checkedIn($session, $seat);
        $this->submitLast($session, $teacher);
        [$timed, [$timer]] = $this->taughtClass();
        $this->arrange($timed, ['type' => 'hourly', 'amount' => $this->amount(3600), 'hours' => 'taught']);
        $this->submitLast($timed, $timer);
        [$unset, [$unsetTeacher]] = $this->taughtClass();
        $this->submitLast($unset, $unsetTeacher);
        $this->aClass(30);
        $this->travelTo(now()->addDays(4));
        $line = $this->earningsOf($session)[$teacher->id][0];
        $this->approveLine($line);
        [, $as] = $this->treasurer();
        $this->record($teacher, [$line], $as)->assertStatus(201);
        $this->travelBack();
    }

    /**
     * How many statements each report's rows and totals take, by key, for the last twenty days.
     *
     * @return array<string, int>
     */
    private function statementsOfRuns(): array
    {
        $counts = [];
        foreach (self::KEYS as $key) {
            $definition = $this->definition($key);
            $query = $this->reportQuery(in_array($key, self::PERIODS, true) ? $this->day(now()->subDays(20)) : $this->today(), $this->today());
            $counts[$key] = $this->statementsOf(static function () use ($definition, $query): void {
                $definition->rows($query, 1000);
                $definition->moneyTotals($query);
            });
        }

        return $counts;
    }

    /**
     * The organization's days.
     */
    private function days(): MembershipDays
    {
        return $this->app->make(MembershipDays::class);
    }
}
