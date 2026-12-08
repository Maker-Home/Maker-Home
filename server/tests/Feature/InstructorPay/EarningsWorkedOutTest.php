<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Contracts\EventGround\ClassEnding;
use App\Contracts\HasDeferredSteps;
use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Events\EventAudience;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Areas\Area;
use App\Models\Courses\Course;
use App\Models\Documents\Document;
use App\Models\Events\Event;
use App\Models\InstructorPay\SubmittedPayArrangement;
use App\Models\People\Person;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Services\Audit\MigrationWindow;
use App\Services\Courses\Courses;
use App\Services\Events\EventBook;
use App\Services\InstructorPay\EarningFactsListener;
use App\Services\InstructorPay\EarningFigures;
use App\Services\InstructorPay\EarningsAtSubmission;
use App\Services\InstructorPay\InstructorEarnings;
use App\Services\InstructorPay\PayArrangementTables;
use App\Services\Pricing\PricingQuotes;
use App\Services\Pricing\TaxTable;
use App\Services\Registrations\AttendanceSubmissions;
use App\Services\Registrations\Registrations;
use App\Support\ActedBy;
use App\Support\Courses\NewCourse;
use App\Support\EventGround\ClassEndings;
use App\Support\Events\EventInput;
use App\Support\Events\PricingLevelInput;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Database\Fixtures\PricingFixture;
use Database\Fixtures\RegistrationFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\ApiTestCase;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\InstructorPay\FailingClassEnding;

/**
 * What each instructor earned, worked out when a class's attendance is submitted (docs/design.md INS-3,
 * INS-4, P7): one `pay` line for each instructor the class kept, worked from what it kept, for each type
 * of arrangement with its edges; whole units, the units left over going to the lowest row keys, so the
 * lines of a class total what it earned; no line for none and for nothing set; the facts kept on each line;
 * nothing kept by a submission that fails after the lines are made; a submission that works, making
 * no line, and a job that works nothing out, while the migration is pending, and the lines that class gets
 * once from the deferred step after it; fees before tax for a taxed seat, refunded in part; and a head
 * for each person checked in, not for one who waits on the agreement, and once for two registrations.
 */
final class EarningsWorkedOutTest extends EarningsTestCase
{
    /** The migration that adds the tables of what instructors earned. */
    private const string EARNINGS_MIGRATION = '2026_11_18_466101_add_instructor_earnings.php';

    /** The migration whose deferred step works out the classes submitted while that one was pending. */
    private const string CATCH_UP_MIGRATION = '2026_11_18_467101_work_out_the_classes_submitted_before_earnings_were_kept.php';

    public function test_a_flat_amount_for_the_class_is_divided_by_uneven_percents_and_the_unit_left_over_goes_to_the_lowest_row_key(): void
    {
        [$event, [$first, $second]] = $this->taughtClass(2);
        $this->arrange($event, ['type' => 'flat', 'amount' => $this->amount(10001), 'per' => 'class', 'shares' => [['personId' => $first->public_id, 'percent' => 70], ['personId' => $second->public_id, 'percent' => 30]]]);

        $this->submitLast($event, $first);

        $lower = min($first->id, $second->id);
        $this->assertSame([$first->id => 7000 + ($lower === $first->id ? 1 : 0), $second->id => 3000 + ($lower === $second->id ? 1 : 0)], $this->totalsOf($event));
        $this->assertSame(10001, array_sum($this->totalsOf($event)), 'The lines total what the class earned.');
        $line = array_values(array_filter($this->listed($event), static fn (array $one): bool => $one['instructor']['id'] === $first->public_id))[0];
        $this->assertSame('pay', $line['type']);
        $this->assertSame('waiting', $line['status']);
        $this->assertNull($line['corrects']);
        $this->assertSame(['type' => 'flat', 'amount' => $this->amount(10001), 'per' => 'class', 'hours' => null, 'percent' => null, 'materialsFeeCounts' => null], ApiTestCase::withoutTags($line['facts']['terms']));
        $this->assertSame([1, 7200, 7200, 0, 70], [$line['facts']['meetings'], $line['facts']['scheduledSeconds'], $line['facts']['taughtSeconds'], $line['facts']['headCount'], $line['facts']['percent']]);
        $this->assertSame($event->public_id, $line['event']['id']);
        $this->assertStringStartsWith('Safety class one', $line['event']['name']);
    }

    public function test_a_flat_amount_for_each_meeting_of_a_class_of_three_meetings_is_divided_in_equal_parts(): void
    {
        $event = $this->aClass(meetings: 3);
        $people = [$this->people->withSignIn(), $this->people->withSignIn(), $this->people->withSignIn()];
        $this->teach($event, $people);
        $this->arrange($event, ['type' => 'flat', 'amount' => $this->amount(1001), 'per' => 'meeting']);

        $this->submitLast($event, $people[0]);

        $keys = array_map(static fn (Person $person): int => $person->id, $people);
        sort($keys);
        // 3003 by 34, 33 and 33: 1021, 990 and 990, and the two units left to the two lowest row keys.
        $this->assertSame([$keys[0] => 1022, $keys[1] => 991, $keys[2] => 990], array_replace(array_flip($keys), $this->totalsOf($event)));
        $this->assertSame(3, $this->earningsOf($event)[$keys[0]][0]->meetings);
    }

    public function test_by_the_head_counts_each_person_once_for_the_class_and_nobody_who_was_not_checked_in(): void
    {
        $event = $this->aClass(meetings: 2);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->arrange($event, ['type' => 'perAttendee', 'amount' => $this->amount(800)]);
        $both = $this->registered($event);
        $once = $this->registered($event);
        $this->registered($event);
        [$first, $second] = $this->meetings($event);
        $this->checkedIn($event, $both, $first);
        $this->checkedIn($event, $both, $second);
        $this->checkedIn($event, $once, $second);

        $this->submitLast($event, $teacher);

        $this->assertSame([$teacher->id => 1600], $this->totalsOf($event));
        $this->assertSame(2, $this->earningsOf($event)[$teacher->id][0]->head_count);
    }

    public function test_by_the_head_with_nobody_checked_in_gives_each_instructor_a_line_of_nothing(): void
    {
        [$event, [$first, $second]] = $this->taughtClass(2);
        $this->arrange($event, ['type' => 'perAttendee', 'amount' => $this->amount(800)]);
        $this->registered($event);

        $this->submitLast($event, $first);

        $this->assertSame([$first->id => 0, $second->id => 0], array_replace([$first->id => null, $second->id => null], $this->totalsOf($event)));
    }

    public function test_by_the_head_counts_the_guests_recorded_as_present_with_a_person(): void
    {
        $event = $this->guestClass(2);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->arrange($event, ['type' => 'perAttendee', 'amount' => $this->amount(500)]);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $this->callOperationFromRead('POST', '/api/v1/people/'.$member->public_id.'/eventRegistrations', ['eventId' => $event->public_id, 'guestCount' => 2], [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value])->assertStatus(201);
        $registration = $this->stored(Registration::class)->where('event_id', $event->id)->sole();
        $checkIn = $this->checkedIn($event, $registration, $this->meetings($event)[0]);
        $this->travelTo($this->meetings($event)[0]->starts_at->addMinutes(6));
        $this->callOperationFromRead('PATCH', '/api/v1/eventCheckIns/'.$checkIn, ['guestsPresent' => 1], $this->eventsAdmin())->assertStatus(200);
        $this->travelBack();

        $this->submitLast($event, $teacher);

        $this->assertSame([$teacher->id => 1000], $this->totalsOf($event), 'The person and the one guest who came.');
    }

    public function test_by_the_hours_scheduled_each_instructor_is_paid_their_own_hours_undivided(): void
    {
        $event = $this->aClass(meetings: 2);
        $people = [$this->people->withSignIn(), $this->people->withSignIn()];
        $this->teach($event, $people);
        $this->arrange($event, ['type' => 'hourly', 'amount' => $this->amount(2500), 'hours' => 'scheduled']);

        $this->submitLast($event, $people[0]);

        $this->assertSame([$people[0]->id => 10000, $people[1]->id => 10000], array_replace([$people[0]->id => null, $people[1]->id => null], $this->totalsOf($event)));
        $this->assertSame(14400, $this->earningsOf($event)[$people[0]->id][0]->scheduled_seconds);
    }

    public function test_by_the_hours_taught_a_start_and_the_submission_count_and_no_time_recorded_takes_the_scheduled_time(): void
    {
        [$event, $teaching] = $this->taughtClass(2);
        $this->arrange($event, ['type' => 'hourly', 'amount' => $this->amount(2500), 'hours' => 'taught']);
        $meeting = $this->meetings($event)[0];
        $starter = $teaching[0];
        $this->travelTo($meeting->starts_at->addMinutes(10));
        [, $as] = $this->signedIn(person: $starter);
        $this->callOperationFromRead('POST', '/api/v1/eventMeetings/'.$meeting->public_id.'/timeEntries/'.$starter->public_id.'/start', headers: $as)->assertStatus(200);
        $this->travelBack();

        $this->submitLast($event, $starter);

        // Started ten minutes in, stopped by the submission at thirty: 1200 seconds, 833.33 to the nearest unit.
        $this->assertSame([$starter->id => 833, $teaching[1]->id => 5000], array_replace([$starter->id => null, $teaching[1]->id => null], $this->totalsOf($event)));
        $this->assertSame(1200, $this->earningsOf($event)[$starter->id][0]->taught_seconds);
        $this->assertSame(7200, $this->earningsOf($event)[$teaching[1]->id][0]->taught_seconds, 'Not recorded: the scheduled time stands.');
    }

    public function test_by_the_hours_taught_a_start_with_no_stop_takes_the_scheduled_end(): void
    {
        $event = $this->aClass(meetings: 2);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->arrange($event, ['type' => 'hourly', 'amount' => $this->amount(3600), 'hours' => 'taught']);
        $first = $this->meetings($event)[0];
        $this->travelTo($first->starts_at->addMinutes(30));
        [, $as] = $this->signedIn(person: $teacher);
        $this->callOperationFromRead('POST', '/api/v1/eventMeetings/'.$first->public_id.'/timeEntries/'.$teacher->public_id.'/start', headers: $as)->assertStatus(200);
        $this->travelBack();

        $this->submitLast($event, $teacher);

        // The first meeting from thirty minutes in to its scheduled end, the second as scheduled.
        $this->assertSame([$teacher->id => 5400 + 7200], $this->totalsOf($event));
    }

    public function test_a_percent_of_the_fees_counts_what_was_paid_less_a_refund_made_before_the_submission(): void
    {
        $event = $this->membersClass(price: 2500, days: 3);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->arrange($event, ['type' => 'feePercent', 'percent' => 30, 'materialsFeeCounts' => false]);
        $this->paidSeat($event);
        $refunded = $this->paidSeat($event);
        $this->refund($this->paymentOf($refunded), 1000);

        $this->submitLast($event, $teacher);

        $this->assertSame([$teacher->id => 1200], $this->totalsOf($event), 'Thirty percent of 4000.');
        $this->assertSame(4000, $this->earningsOf($event)[$teacher->id][0]->fees_collected);
    }

    public function test_a_percent_of_the_fees_is_rounded_to_the_nearest_unit_a_half_up(): void
    {
        $up = $this->membersClass(price: 10001, days: 3);
        $half = $this->membersClass(price: 1001, days: 3);
        $teacher = $this->people->withSignIn();
        foreach ([$up, $half] as $event) {
            $this->teach($event, [$teacher]);
            $this->paidSeat($event);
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
        foreach ([$counted, $left] as $event) {
            $this->teach($event, [$teacher]);
            $this->paidSeat($event);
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
        [$event, [$teacher]] = $this->taughtClass();
        $this->arrange($event, ['type' => 'feePercent', 'percent' => 40, 'materialsFeeCounts' => true]);
        $this->checkedIn($event, $this->registered($event), $this->meetings($event)[0]);

        $this->submitLast($event, $teacher);

        $this->assertSame([$teacher->id => 0], $this->totalsOf($event));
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

    public function test_the_lines_are_worked_from_what_the_class_kept_and_not_from_its_course_or_instructors_later(): void
    {
        [$event, [$first, $second]] = $this->taughtClass(2);
        [, $as] = $this->treasurer();
        $this->setCourse($this->courseOf($event), ['type' => 'flat', 'amount' => $this->amount(6000), 'per' => 'class'], $as)->assertStatus(200);
        $this->submitLast($event, $first);
        $this->setCourse($this->courseOf($event), ['type' => 'flat', 'amount' => $this->amount(90000), 'per' => 'class'], $as)->assertStatus(200);
        $this->teach($event, [$first, $second, $this->people->withSignIn()]);

        $this->assertSame([$first->id => 3000, $second->id => 3000], array_replace([$first->id => null, $second->id => null], array_map(static fn (array $figure): int => $figure['amount']->amount, $this->app->make(EarningFigures::class)->of($this->fresh($event)))));
        $this->assertSame(6000, array_sum($this->totalsOf($event)));
    }

    public function test_a_submission_that_fails_after_the_lines_are_made_keeps_none(): void
    {
        [$event, [$teacher]] = $this->taughtClass();
        $this->arrange($event, ['type' => 'flat', 'amount' => $this->amount(5000), 'per' => 'class']);
        $this->app->make(ClassEndings::class)->registerLast(static fn (): ClassEnding => new FailingClassEnding);
        $this->travelTo($this->meetings($event)[0]->starts_at->addMinutes(30));

        try {
            $this->app->make(AttendanceSubmissions::class)->submit($this->fresh($event), ActedBy::person($teacher));
            $this->fail('The submission fails.');
        } catch (\RuntimeException) {
        }

        $this->assertSame([], $this->earningsOf($event));
        $this->assertNull($this->fresh($event)->attendance_submitted_at);
    }

    public function test_while_the_migration_is_pending_attendance_is_submitted_and_no_line_is_made(): void
    {
        [$event, [$teacher]] = $this->taughtClass();
        $this->arrange($event, ['type' => 'flat', 'amount' => $this->amount(5000), 'per' => 'class']);
        $window = $this->app->make(MigrationWindow::class);
        $this->travelTo($this->meetings($event)[0]->starts_at->addMinutes(30));
        [, $teacherAs] = $this->signedIn(person: $teacher);
        [, $as] = $this->treasurer();

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('DROP TABLE reimbursement_receipts, reimbursement_requests, instructor_payment_voids, instructor_payment_lines, instructor_payments, instructor_earning_approvals, instructor_earnings');
            });
            $this->app->instance(PayArrangementTables::class, new PayArrangementTables($this->app->make(ConnectionResolverInterface::class)));
            foreach ([InstructorEarnings::class, EarningsAtSubmission::class, EarningFactsListener::class] as $holder) {
                $this->app->forgetInstance($holder);
            }

            $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $teacherAs)->assertStatus(200);

            $this->assertNotNull($this->fresh($event)->attendance_submitted_at);
            $this->assertTrue($this->stored(SubmittedPayArrangement::class)->where('event_id', $event->id)->exists());
            $this->assertFalse(Schema::hasTable('instructor_earnings'), 'Nothing asked of a table that is not there.');
            $this->callOperation('GET', '/api/v1/instructorEarnings', headers: $as)->assertStatus(200)->assertJsonPath('items', []);
            $this->assertSame(0, $this->app->make(InstructorEarnings::class)->workOutAgain($event->public_id), 'The job works nothing out while the tables are not there.');
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(PayArrangementTables::class);
        }
    }

    public function test_a_class_submitted_while_the_migration_was_pending_gets_its_lines_from_the_deferred_step_once(): void
    {
        [$event, [$teacher]] = $this->taughtClass();
        $this->arrange($event, ['type' => 'flat', 'amount' => $this->amount(5000), 'per' => 'class']);
        $window = $this->app->make(MigrationWindow::class);
        $this->travelTo($this->meetings($event)[0]->starts_at->addMinutes(30));
        [, $teacherAs] = $this->signedIn(person: $teacher);
        $holders = [InstructorEarnings::class, EarningsAtSubmission::class, EarningFactsListener::class];

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('DROP TABLE reimbursement_receipts, reimbursement_requests, instructor_payment_voids, instructor_payment_lines, instructor_payments, instructor_earning_approvals, instructor_earnings');
            });
            $this->app->instance(PayArrangementTables::class, new PayArrangementTables($this->app->make(ConnectionResolverInterface::class)));
            foreach ($holders as $holder) {
                $this->app->forgetInstance($holder);
            }
            $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $teacherAs)->assertStatus(200);
            $this->travelBack();

            $added = require database_path('migrations/'.self::EARNINGS_MIGRATION);
            $window->during(static function () use ($added): void {
                $added->up();
            });
            $this->app->instance(PayArrangementTables::class, new PayArrangementTables($this->app->make(ConnectionResolverInterface::class)));
            foreach ($holders as $holder) {
                $this->app->forgetInstance($holder);
            }
            $this->assertSame([], $this->earningsOf($event));

            $steps = require database_path('migrations/'.self::CATCH_UP_MIGRATION);
            $this->assertInstanceOf(HasDeferredSteps::class, $steps);
            for ($run = 1; $run <= 2; $run++) {
                foreach ($steps->deferredSteps() as $step) {
                    $window->during(static fn (): int => $step->perform(DB::connection()));
                }
                $this->workEarnings();
                $this->assertSame([$teacher->id => 5000], $this->totalsOf($event), "Run {$run}: the class has its pay line, once.");
            }
            $this->assertCount(1, $this->earningsOf($event)[$teacher->id]);
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(PayArrangementTables::class);
            foreach ($holders as $holder) {
                $this->app->forgetInstance($holder);
            }
        }
    }

    public function test_a_percent_of_the_fees_counts_a_taxed_seat_before_tax_and_a_part_refund_by_what_it_gave_back_of_the_price(): void
    {
        // The price quote of the server, with its tax table, in place of the base's stand-in.
        $this->app->instance(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        $this->app->forgetInstance(Registrations::class);
        $this->registrations = $this->app->make(RegistrationFixture::class);
        $this->app->make(PricingFixture::class)->taxClass(['Sales tax' => 75200], [InvoiceLineType::ClassSeat]);
        try {
            $event = $this->membersClass(price: 2500, days: 3);
            $teacher = $this->people->withSignIn();
            $this->teach($event, [$teacher]);
            $this->arrange($event, ['type' => 'feePercent', 'percent' => 100, 'materialsFeeCounts' => false]);
            $seat = $this->paidSeat($event);
            $this->assertSame(2688, $this->paymentOf($seat)->amount, 'The seat of 2500 with 188 of tax.');

            $this->submitLast($event, $teacher);
            $this->assertSame([$teacher->id => 2500], $this->totalsOf($event), 'Before tax.');

            $this->refund($this->paymentOf($seat), 1000);
            $this->workEarnings();

            $this->assertSame([$teacher->id => 1570], $this->totalsOf($event), '2500 less the 930 of the price the refund gave back.');
            $this->assertSame(1570, $this->earningsOf($event)[$teacher->id][1]->fees_collected);
        } finally {
            // The run's database is shared by the tests after this one: a class seat goes back to no class.
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(TaxTable::class)->putTypeInClass(InvoiceLineType::ClassSeat, null, null));
        }
    }

    public function test_by_the_head_a_person_who_arrived_and_waits_on_the_agreement_is_no_head(): void
    {
        $event = $this->events->event('Safety class one', [$this->category], EventFixture::area($this->ground->area()), $this->at(3), ['courseId' => $this->ground->membersCourse($this->money(0), 10)->id, 'audience' => EventAudience::Members, 'agreementsAsked' => true]);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->arrange($event, ['type' => 'perAttendee', 'amount' => $this->amount(800)]);
        $signed = $this->registered($event);
        $waits = $this->registered($event);
        $this->checkedIn($event, $signed, $this->meetings($event)[0]);
        $made = DB::transaction(fn (): Document => $this->app->make(TestAgreements::class)->create('Liability release', 'The new text.', false, null));
        $this->assertInstanceOf(Document::class, $made);
        // The class's area lists a new agreement nobody has signed, so the class asks it (ACC-30, AGR-4).
        $this->app->make(SignedAgreementFixture::class)->requireOn($this->stored(Area::class)->whereKey($this->firstAreaKey($event))->sole(), $made);
        $arrived = $this->checkedIn($event, $waits, $this->meetings($event)[0]);
        $this->assertNull($this->stored(EventCheckIn::class)->where('public_id', $arrived)->sole()->checked_in_at, 'They arrived and wait on the agreement.');

        $this->submitLast($event, $teacher);

        $this->assertSame([$teacher->id => 800], $this->totalsOf($event));
    }

    public function test_by_the_head_a_person_with_two_registrations_of_the_class_both_checked_in_is_one_head(): void
    {
        $event = $this->aClass();
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->arrange($event, ['type' => 'perAttendee', 'amount' => $this->amount(800)]);
        $first = $this->registered($event);
        $second = $this->registered($event);
        $this->checkedIn($event, $first, $this->meetings($event)[0]);
        $this->checkedIn($event, $second, $this->meetings($event)[0]);
        // As a merge leaves them: the one canceled, both now the one person's.
        DB::transaction(function () use ($first, $second): void {
            $moved = $this->stored(Registration::class)->whereKey($second->id)->sole();
            $moved->person_id = $first->person_id;
            $moved->canceled_at = CarbonImmutable::now();
            $moved->save();
        });

        $this->submitLast($event, $teacher);

        $this->assertSame([$teacher->id => 800], $this->totalsOf($event));
        $this->assertSame(1, $this->earningsOf($event)[$teacher->id][0]->head_count);
    }

    /**
     * A free class for everyone that asks no agreement and takes guests, of a course of its own.
     *
     * @param  int  $guestLimit  How many guests one registration may bring.
     */
    private function guestClass(int $guestLimit): Event
    {
        $course = $this->app->make(Courses::class)->create(new NewCourse('Sample open course '.bin2hex(random_bytes(3)), 'Text.', [new PricingLevelInput(null, null, null, $this->money(0), $this->money(0), null, null)], 7200, 10, [], EventAudience::Everyone, false, [$this->category->id]));
        $this->assertInstanceOf(Course::class, $course);
        $book = $this->app->make(EventBook::class);
        $start = $this->at(3);
        $class = $book->create(new EventInput(['courseId', 'guestLimit'], courseId: $course->public_id, guestLimit: $guestLimit), null, EventFixture::inAreas(), [EventFixture::meetingIn($this->ground->area(), null, $start, $start->modify('+2 hours'))]);
        $this->assertInstanceOf(Event::class, $class);
        $published = $this->app->make(EventFixture::class)->publish($class);
        $this->assertInstanceOf(Event::class, $published);

        return $class;
    }
}
