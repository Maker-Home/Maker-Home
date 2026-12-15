<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Sessions\SessionEnding;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Sessions\ProgramAudience;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\InstructorPay\SubmittedPayArrangement;
use App\Models\People\Person;
use App\Models\Registrations\CheckIn;
use App\Models\Registrations\Registration;
use App\Services\Audit\MigrationWindow;
use App\Services\InstructorPay\EarningDetailsListener;
use App\Services\InstructorPay\EarningFigures;
use App\Services\InstructorPay\EarningsAtSubmission;
use App\Services\InstructorPay\PayArrangementTables;
use App\Services\InstructorPay\PersonEarnings;
use App\Services\Pricing\PricingQuotes;
use App\Services\Pricing\TaxTable;
use App\Services\Registrations\AttendanceSubmissions;
use App\Services\Registrations\Registrations;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\Sessions\SessionEndings;
use Carbon\CarbonImmutable;
use Database\Fixtures\PricingFixture;
use Database\Fixtures\RegistrationFixture;
use Database\Fixtures\SessionFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\ApiTestCase;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\InstructorPay\FailingSessionEnding;

/**
 * What each instructor earned, worked out when a session's attendance is submitted (docs/design.md INS-3,
 * INS-4, P7): one `pay` line for each instructor the class kept, worked from what it kept, for each type
 * of arrangement with its edges; whole units, the units left over going to the lowest row keys, so the
 * lines of a class total what it earned; no line for none and for nothing set; the facts kept on each line;
 * nothing kept by a submission that fails after the lines are made; a submission that works, making
 * no line, and a job that works nothing out, while the migration is pending;
 * fees before tax for a taxed seat, refunded in part; and a head
 * for each person checked in, not for one who waits on the agreement, and once for two registrations.
 */
final class EarningsWorkedOutTest extends EarningsTestCase
{
    public function test_a_flat_amount_for_the_class_is_divided_by_uneven_percents_and_the_unit_left_over_goes_to_the_lowest_row_key(): void
    {
        [$session, [$first, $second]] = $this->taughtClass(2);
        $this->arrange($session, ['type' => 'flat', 'amount' => $this->amount(10001), 'shares' => [['personId' => $first->public_id, 'percent' => 70], ['personId' => $second->public_id, 'percent' => 30]]]);

        $this->submitLast($session, $first);

        $lower = min($first->id, $second->id);
        $this->assertSame([$first->id => 7000 + ($lower === $first->id ? 1 : 0), $second->id => 3000 + ($lower === $second->id ? 1 : 0)], $this->totalsOf($session));
        $this->assertSame(10001, array_sum($this->totalsOf($session)), 'The lines total what the class earned.');
        $line = array_values(array_filter($this->listed($session), static fn (array $one): bool => $one['person']['id'] === $first->public_id))[0];
        $this->assertSame('pay', $line['type']);
        $this->assertSame('waiting', $line['status']);
        $this->assertNull($line['corrects']);
        $this->assertSame(['type' => 'flat', 'amount' => $this->amount(10001), 'hours' => null, 'percent' => null, 'materialsFeeCounts' => null], ApiTestCase::withoutTags($line['details']['terms']));
        $this->assertSame([7200, 7200, 0, 70], [$line['details']['scheduledSeconds'], $line['details']['taughtSeconds'], $line['details']['headCount'], $line['details']['percent']]);
        $this->assertSame($session->public_id, $line['session']['id']);
        $this->assertStringStartsWith('Safety class one', $line['session']['name']);
    }

    public function test_a_flat_amount_with_no_shares_is_divided_in_equal_parts(): void
    {
        $session = $this->aClass();
        $people = [$this->people->withSignIn(), $this->people->withSignIn(), $this->people->withSignIn()];
        $this->teach($session, $people);
        $this->arrange($session, ['type' => 'flat', 'amount' => $this->amount(3003)]);

        $this->submitLast($session, $people[0]);

        $keys = array_map(static fn (Person $person): int => $person->id, $people);
        sort($keys);
        // 3003 by 34, 33 and 33: 1021, 990 and 990, and the two units left to the two lowest row keys.
        $this->assertSame([$keys[0] => 1022, $keys[1] => 991, $keys[2] => 990], array_replace(array_flip($keys), $this->totalsOf($session)));
    }

    public function test_by_the_head_counts_each_person_checked_in_and_nobody_who_was_not(): void
    {
        $session = $this->aClass();
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $this->arrange($session, ['type' => 'perAttendee', 'amount' => $this->amount(800)]);
        $came = $this->registered($session);
        $alsoCame = $this->registered($session);
        $this->registered($session);
        $this->checkedIn($session, $came);
        $this->checkedIn($session, $alsoCame);

        $this->submitLast($session, $teacher);

        $this->assertSame([$teacher->id => 1600], $this->totalsOf($session));
        $this->assertSame(2, $this->earningsOf($session)[$teacher->id][0]->head_count);
    }

    public function test_by_the_head_with_nobody_checked_in_gives_each_instructor_a_line_of_nothing(): void
    {
        [$session, [$first, $second]] = $this->taughtClass(2);
        $this->arrange($session, ['type' => 'perAttendee', 'amount' => $this->amount(800)]);
        $this->registered($session);

        $this->submitLast($session, $first);

        $this->assertSame([$first->id => 0, $second->id => 0], array_replace([$first->id => null, $second->id => null], $this->totalsOf($session)));
    }

    public function test_by_the_hours_scheduled_each_instructor_is_paid_their_own_hours_undivided(): void
    {
        $session = $this->aClass();
        $people = [$this->people->withSignIn(), $this->people->withSignIn()];
        $this->teach($session, $people);
        $this->arrange($session, ['type' => 'hourly', 'amount' => $this->amount(2500), 'hours' => 'scheduled']);

        $this->submitLast($session, $people[0]);

        $this->assertSame([$people[0]->id => 5000, $people[1]->id => 5000], array_replace([$people[0]->id => null, $people[1]->id => null], $this->totalsOf($session)));
        $this->assertSame(7200, $this->earningsOf($session)[$people[0]->id][0]->scheduled_seconds);
    }

    public function test_by_the_hours_taught_a_start_and_the_submission_count_and_no_time_recorded_takes_the_scheduled_time(): void
    {
        [$session, $teaching] = $this->taughtClass(2);
        $this->arrange($session, ['type' => 'hourly', 'amount' => $this->amount(2500), 'hours' => 'taught']);
        $starter = $teaching[0];
        $this->travelTo($session->starts_at->addMinutes(10));
        [, $as] = $this->signedIn(person: $starter);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/timeEntries/'.$starter->public_id.'/start', headers: $as)->assertStatus(200);
        $this->travelBack();

        $this->submitLast($session, $starter);

        // Started ten minutes in, stopped by the submission at thirty: 1200 seconds, 833.33 to the nearest unit.
        $this->assertSame([$starter->id => 833, $teaching[1]->id => 5000], array_replace([$starter->id => null, $teaching[1]->id => null], $this->totalsOf($session)));
        $this->assertSame(1200, $this->earningsOf($session)[$starter->id][0]->taught_seconds);
        $this->assertSame(7200, $this->earningsOf($session)[$teaching[1]->id][0]->taught_seconds, 'Not recorded: the scheduled time stands.');
    }

    public function test_by_the_hours_taught_a_start_with_no_stop_takes_the_scheduled_end(): void
    {
        $session = $this->aClass();
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $this->arrange($session, ['type' => 'hourly', 'amount' => $this->amount(3600), 'hours' => 'taught']);
        $this->travelTo($session->starts_at->addMinutes(30));
        [, $as] = $this->signedIn(person: $teacher);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/timeEntries/'.$teacher->public_id.'/start', headers: $as)->assertStatus(200);
        $this->travelBack();

        $this->submitLast($session, $teacher);

        // From thirty minutes in to its scheduled end.
        $this->assertSame([$teacher->id => 5400], $this->totalsOf($session));
    }

    public function test_a_percent_of_the_fees_counts_what_was_paid_less_a_refund_made_before_the_submission(): void
    {
        $session = $this->membersClass(price: 2500, days: 3);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $this->arrange($session, ['type' => 'feePercent', 'percent' => 30, 'materialsFeeCounts' => false]);
        $this->paidSeat($session);
        $refunded = $this->paidSeat($session);
        $this->refund($this->paymentOf($refunded), 1000);

        $this->submitLast($session, $teacher);

        $this->assertSame([$teacher->id => 1200], $this->totalsOf($session), 'Thirty percent of 4000.');
        $this->assertSame(4000, $this->earningsOf($session)[$teacher->id][0]->fees_collected);
    }

    public function test_a_percent_of_the_fees_is_rounded_to_the_nearest_unit_a_half_up(): void
    {
        $up = $this->membersClass(price: 10001, days: 3);
        $half = $this->membersClass(price: 1001, days: 3);
        $teacher = $this->people->withSignIn();
        foreach ([$up, $half] as $session) {
            $this->teach($session, [$teacher]);
            $this->paidSeat($session);
        }
        $this->arrange($up, ['type' => 'feePercent', 'percent' => 60, 'materialsFeeCounts' => false]);
        $this->arrange($half, ['type' => 'feePercent', 'percent' => 50, 'materialsFeeCounts' => false]);

        $this->submitLast($up, $teacher);
        $this->submitLast($half, $teacher);

        $this->assertSame([$teacher->id => 6001], $this->totalsOf($up), 'Sixty percent of 10001 is 6000.6.');
        $this->assertSame([$teacher->id => 501], $this->totalsOf($half), 'Half of 1001 is 500.5.');
    }

    public function test_a_percent_of_the_fees_counts_the_materials_fee_only_where_the_terms_say(): void
    {
        $counted = $this->twoPriceClass(member: 3000, materials: 800);
        $left = $this->twoPriceClass(member: 3000, materials: 800);
        $teacher = $this->people->withSignIn();
        foreach ([$counted, $left] as $session) {
            $this->teach($session, [$teacher]);
            $this->paidSeat($session);
        }
        $this->arrange($counted, ['type' => 'feePercent', 'percent' => 50, 'materialsFeeCounts' => true]);
        $this->arrange($left, ['type' => 'feePercent', 'percent' => 50, 'materialsFeeCounts' => false]);

        $this->submitLast($counted, $teacher);
        $this->submitLast($left, $teacher);

        $this->assertSame([$teacher->id => 1900], $this->totalsOf($counted));
        $this->assertSame([$teacher->id => 1500], $this->totalsOf($left));
    }

    public function test_a_free_class_paid_a_percent_of_the_fees_gives_a_line_of_nothing(): void
    {
        [$session, [$teacher]] = $this->taughtClass();
        $this->arrange($session, ['type' => 'feePercent', 'percent' => 40, 'materialsFeeCounts' => true]);
        $this->checkedIn($session, $this->registered($session));

        $this->submitLast($session, $teacher);

        $this->assertSame([$teacher->id => 0], $this->totalsOf($session));
    }

    public function test_a_class_set_to_none_and_one_with_nothing_set_get_no_line(): void
    {
        [$none, [$teacher]] = $this->taughtClass();
        [$unset, [$other]] = $this->taughtClass();
        $this->arrange($none, ['type' => 'none']);

        $this->submitLast($none, $teacher);
        $this->submitLast($unset, $other);

        $this->assertSame([], $this->earningsOf($none));
        $this->assertSame([], $this->earningsOf($unset));
        $this->assertSame([], $this->app->make(EarningFigures::class)->of($this->fresh($unset)));
    }

    public function test_the_lines_are_worked_from_what_the_class_kept_and_not_from_its_program_or_instructors_later(): void
    {
        [$session, [$first, $second]] = $this->taughtClass(2);
        [, $as] = $this->treasurer();
        $this->setProgram($this->programOf($session), ['type' => 'flat', 'amount' => $this->amount(6000)], $as)->assertStatus(200);
        $this->submitLast($session, $first);
        $this->setProgram($this->programOf($session), ['type' => 'flat', 'amount' => $this->amount(90000)], $as)->assertStatus(200);
        $this->teach($session, [$first, $second, $this->people->withSignIn()]);

        $this->assertSame([$first->id => 3000, $second->id => 3000], array_replace([$first->id => null, $second->id => null], array_map(static fn (array $figure): int => $figure['amount']->amount, $this->app->make(EarningFigures::class)->of($this->fresh($session)))));
        $this->assertSame(6000, array_sum($this->totalsOf($session)));
    }

    public function test_a_submission_that_fails_after_the_lines_are_made_keeps_none(): void
    {
        [$session, [$teacher]] = $this->taughtClass();
        $this->arrange($session, ['type' => 'flat', 'amount' => $this->amount(5000)]);
        $this->app->make(SessionEndings::class)->registerLast(static fn (): SessionEnding => new FailingSessionEnding);
        $this->travelTo($session->starts_at->addMinutes(30));

        try {
            $this->app->make(AttendanceSubmissions::class)->submit($this->fresh($session), ActedBy::person($teacher));
            $this->fail('The submission fails.');
        } catch (\RuntimeException) {
        }

        $this->assertSame([], $this->earningsOf($session));
        $this->assertNull($this->fresh($session)->attendance_submitted_at);
    }

    public function test_while_the_migration_is_pending_attendance_is_submitted_and_no_line_is_made(): void
    {
        [$session, [$teacher]] = $this->taughtClass();
        $this->arrange($session, ['type' => 'flat', 'amount' => $this->amount(5000)]);
        $window = $this->app->make(MigrationWindow::class);
        $this->travelTo($session->starts_at->addMinutes(30));
        [, $teacherAs] = $this->signedIn(person: $teacher);
        [, $as] = $this->treasurer();

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('DROP TABLE reimbursement_receipts, reimbursement_requests, person_payment_voids, person_payment_lines, person_payments, person_earning_approvals, person_earnings');
            });
            $this->swap(PayArrangementTables::class, new PayArrangementTables($this->app->make(ConnectionResolverInterface::class)));
            foreach ([PersonEarnings::class, EarningsAtSubmission::class, EarningDetailsListener::class] as $holder) {
                $this->app->forgetInstance($holder);
            }

            $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $teacherAs)->assertStatus(200);

            $this->assertNotNull($this->fresh($session)->attendance_submitted_at);
            $this->assertTrue($this->stored(SubmittedPayArrangement::class)->where('session_id', $session->id)->exists());
            $this->assertFalse(Schema::hasTable('person_earnings'), 'Nothing asked of a table that is not there.');
            $this->callOperation('GET', '/api/v1/personEarnings', headers: $as)->assertStatus(200)->assertJsonPath('items', []);
            $this->assertSame(0, $this->app->make(PersonEarnings::class)->workOutAgain($session->public_id), 'The job works nothing out while the tables are not there.');
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(PayArrangementTables::class);
        }
    }

    public function test_a_percent_of_the_fees_counts_a_taxed_seat_before_tax_and_a_part_refund_by_what_it_gave_back_of_the_price(): void
    {
        // The price quote of the server, with its tax table, in place of the base's stand-in.
        $this->swap(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        $this->app->forgetInstance(Registrations::class);
        $this->registrations = $this->app->make(RegistrationFixture::class);
        $this->app->make(PricingFixture::class)->taxClass(['Sales tax' => 75200], [InvoiceLineType::ClassSeat]);
        try {
            $session = $this->membersClass(price: 2500, days: 3);
            $teacher = $this->people->withSignIn();
            $this->teach($session, [$teacher]);
            $this->arrange($session, ['type' => 'feePercent', 'percent' => 100, 'materialsFeeCounts' => false]);
            $seat = $this->paidSeat($session);
            $this->assertSame(2688, $this->paymentOf($seat)->amount, 'The seat of 2500 with 188 of tax.');

            $this->submitLast($session, $teacher);
            $this->assertSame([$teacher->id => 2500], $this->totalsOf($session), 'Before tax.');

            $this->refund($this->paymentOf($seat), 1000);
            $this->workEarnings();

            $this->assertSame([$teacher->id => 1570], $this->totalsOf($session), '2500 less the 930 of the price the refund gave back.');
            $this->assertSame(1570, $this->earningsOf($session)[$teacher->id][1]->fees_collected);
        } finally {
            // The run's database is shared by the tests after this one: a class seat goes back to no class.
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(TaxTable::class)->putTypeInClass(InvoiceLineType::ClassSeat, null, null));
        }
    }

    public function test_by_the_head_a_person_who_arrived_and_waits_on_the_agreement_is_no_head(): void
    {
        $session = $this->sessions->event('Safety class one', [$this->category], SessionFixture::area($this->ground->area()), $this->at(3), ['programId' => $this->ground->membersProgram($this->money(0), 10)->id, 'audience' => ProgramAudience::Members, 'agreementsAsked' => true]);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $this->arrange($session, ['type' => 'perAttendee', 'amount' => $this->amount(800)]);
        $signed = $this->registered($session);
        $waits = $this->registered($session);
        $this->checkedIn($session, $signed);
        $made = DB::transaction(fn (): Document => $this->app->make(TestAgreements::class)->create('Liability release', 'The new text.', [], null));
        $this->assertInstanceOf(Document::class, $made);
        // The session's area lists a new agreement nobody has signed, so the class asks it (ACC-30, AGR-4).
        $this->app->make(SignedAgreementFixture::class)->requireOn($this->stored(Area::class)->whereKey($this->firstAreaKey($session))->sole(), $made);
        $arrived = $this->checkedIn($session, $waits);
        $this->assertNull($this->stored(CheckIn::class)->where('public_id', $arrived)->sole()->checked_in_at, 'They arrived and wait on the agreement.');

        $this->submitLast($session, $teacher);

        $this->assertSame([$teacher->id => 800], $this->totalsOf($session));
    }

    public function test_by_the_head_a_person_with_two_registrations_of_the_class_both_checked_in_is_one_head(): void
    {
        $session = $this->aClass();
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $this->arrange($session, ['type' => 'perAttendee', 'amount' => $this->amount(800)]);
        $first = $this->registered($session);
        $second = $this->registered($session);
        $this->checkedIn($session, $first);
        $this->checkedIn($session, $second);
        // As a merge leaves them: the one canceled, both now the one person's.
        DB::transaction(function () use ($first, $second): void {
            $moved = $this->stored(Registration::class)->whereKey($second->id)->sole();
            $moved->person_id = $first->person_id;
            $moved->canceled_at = CarbonImmutable::now();
            $moved->save();
        });

        $this->submitLast($session, $teacher);

        $this->assertSame([$teacher->id => 800], $this->totalsOf($session));
        $this->assertSame(1, $this->earningsOf($session)[$teacher->id][0]->head_count);
    }
}
