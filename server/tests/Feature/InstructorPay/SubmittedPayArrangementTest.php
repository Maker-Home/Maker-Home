<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Contracts\EventGround\ClassEnding;
use App\Contracts\EventGround\TimedClasses;
use App\Enums\InstructorPay\PayArrangementType;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\InstructorPay\EventPayArrangement;
use App\Models\InstructorPay\EventPayShare;
use App\Models\InstructorPay\SubmittedPayArrangement;
use App\Models\InstructorPay\SubmittedPayShare;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\Events\EventInstructors;
use App\Services\InstructorPay\PayArrangementReader;
use App\Services\InstructorPay\PayArrangementTables;
use App\Services\InstructorPay\PayAtSubmission;
use App\Services\InstructorPay\PayShareReferenceHolder;
use App\Services\Registrations\AttendanceSubmissions;
use App\Support\ActedBy;
use App\Support\Audit\AuditPathViolation;
use App\Support\EventGround\ClassEndings;
use App\Support\InstructorPay\PayTerms;
use App\Support\People\PersonMerge;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\Support\InstructorPay\FailingClassEnding;

/**
 * What a class keeps of how its instructors are paid when its attendance is submitted (docs/design.md
 * INS-3, INS-4, P7): the terms and the shares in force at that moment, answered from then on whatever its
 * course's arrangement or its instructors later say, and by whether it is timed too; none set kept as none
 * set with the equal parts of who taught it, until the one set such a class is given, which may state their
 * percents and is then kept, each kept share's change audited with who made it; nothing kept by a submission that is
 * refused; what is kept never changed, and moved by a merge; a
 * class submitted before anything was kept answered as before; and nothing kept while the migration is
 * pending. The points left over of equal parts follow the people's row keys, whatever their names.
 */
final class SubmittedPayArrangementTest extends InstructorPayTestCase
{
    public function test_a_change_of_the_courses_arrangement_after_the_submission_changes_nothing_of_the_class_nor_whether_it_is_timed(): void
    {
        [$timed, [$teacher]] = $this->taughtClass();
        [$flat, [$other]] = $this->taughtClass();
        [, $as] = $this->payAdmin();
        $this->setCourse($this->courseOf($timed), ['type' => 'hourly', 'amount' => $this->amount(2500), 'hours' => 'taught'], $as)->assertStatus(200);
        $this->setCourse($this->courseOf($flat), ['type' => 'flat', 'amount' => $this->amount(5000), 'per' => 'class'], $as)->assertStatus(200);
        $this->submitAttendance($timed, $teacher);
        $this->submitAttendance($flat, $other);

        $this->setCourse($this->courseOf($timed), ['type' => 'flat', 'amount' => $this->amount(99_999_900), 'per' => 'class'], $as)->assertStatus(200);
        $this->setCourse($this->courseOf($flat), ['type' => 'hourly', 'amount' => $this->amount(9000), 'hours' => 'taught'], $as)->assertStatus(200);

        $this->managed($timed, $as)->assertStatus(200)->assertJsonPath('payArrangement.type', 'hourly')->assertJsonPath('payArrangement.amount.amount', 2500)
            ->assertJsonPath('payArrangement.hours', 'taught')->assertJsonPath('payArrangement.per', null)->assertJsonPath('payArrangement.fromCourse', true)
            ->assertJsonPath('payArrangement.sharesEqual', true)->assertJsonPath('payArrangement.shares', [['personId' => $teacher->public_id, 'name' => $teacher->display_name, 'percent' => 100]]);
        $this->managed($flat, $as)->assertJsonPath('payArrangement.type', 'flat')->assertJsonPath('payArrangement.amount.amount', 5000);
        $classes = $this->app->make(TimedClasses::class);
        $this->assertTrue($classes->isTimed($this->fresh($timed)), 'Timed as it was submitted.');
        $this->assertFalse($classes->isTimed($this->fresh($flat)), 'Not timed, as it was submitted.');
        $this->assertSame([$timed->id], $classes->timedOf([$this->fresh($timed), $this->fresh($flat)]));
        $this->setEvent($timed, ['type' => 'none'], $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->clearEvent($timed, $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
    }

    public function test_an_instructor_named_after_the_submission_changes_nothing_of_the_shares_kept(): void
    {
        [$event, [$first, $second]] = $this->taughtClass(2);
        [, $as] = $this->payAdmin();
        $this->setEvent($event, ['type' => 'flat', 'amount' => $this->amount(20000), 'per' => 'class', 'shares' => [['personId' => $first->public_id, 'percent' => 70], ['personId' => $second->public_id, 'percent' => 30]]], $as)->assertStatus(200);
        $this->submitAttendance($event, $first);

        $this->teach($event, [$first, $second, $this->people->withSignIn()]);

        $shares = $this->managed($event, $as)->assertStatus(200)->assertJsonPath('payArrangement.sharesEqual', false)->assertJsonPath('payArrangement.fromCourse', false)->json('payArrangement.shares');
        $this->assertSame([[$first->public_id, 70], [$second->public_id, 30]], array_map(static fn (array $one): array => [$one['personId'], $one['percent']], $shares));
        $this->setEvent($event, ['type' => 'flat', 'amount' => $this->amount(20000), 'per' => 'class'], $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->assertSame(2, $this->stored(SubmittedPayShare::class)->where('event_id', $event->id)->count());
    }

    public function test_equal_parts_are_kept_as_they_were_in_force(): void
    {
        [$event, $teaching] = $this->taughtClass(3);
        [, $as] = $this->payAdmin();
        $this->setCourse($this->courseOf($event), ['type' => 'perAttendee', 'amount' => $this->amount(800)], $as)->assertStatus(200);
        $before = $this->managed($event, $as)->json('payArrangement');
        $this->submitAttendance($event, $teaching[0]);

        $this->assertTrue($this->app->make(EventInstructors::class)->set($event, [$teaching[0]]));

        $this->assertSame($before, $this->managed($event, $as)->assertJsonPath('payArrangement.sharesEqual', true)->json('payArrangement'));
        $this->assertSame([34, 33, 33], array_map(intval(...), $this->stored(SubmittedPayShare::class)->where('event_id', $event->id)->orderBy('person_id')->pluck('percent')->all()));
    }

    public function test_a_class_submitted_with_nothing_set_keeps_who_taught_it_and_its_one_set_may_state_their_percents(): void
    {
        [$event, [$first, $second]] = $this->taughtClass(2);
        [, $as] = $this->payAdmin();
        $share = static fn (Person $person, int $percent): array => ['personId' => $person->public_id, 'percent' => $percent];
        $this->submitAttendance($event, $first);
        $kept = $this->stored(SubmittedPayArrangement::class)->where('event_id', $event->id)->sole();
        $this->assertNull($kept->keptTerms());
        $classes = $this->app->make(TimedClasses::class);
        $third = $this->people->withSignIn();

        $this->teach($event, [$first, $second, $third]);
        $this->setCourse($this->courseOf($event), ['type' => 'hourly', 'amount' => $this->amount(2500), 'hours' => 'taught'], $as)->assertStatus(200);
        $this->managed($event, $as)->assertJsonPath('payArrangement.type', null)->assertJsonPath('payArrangement.fromCourse', false)->assertJsonPath('payArrangement.sharesEqual', true)
            ->assertJsonPath('payArrangement.shares', [['personId' => $first->public_id, 'name' => $first->display_name, 'percent' => 50], ['personId' => $second->public_id, 'name' => $second->display_name, 'percent' => 50]]);
        $this->assertFalse($classes->isTimed($this->fresh($event)), 'A course\'s later arrangement never flows into a class already submitted.');
        $this->clearEvent($event, $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');

        $hourly = ['type' => 'hourly', 'amount' => $this->amount(3000), 'hours' => 'taught'];
        foreach ([[$share($first, 50), $share($second, 30), $share($third, 20)], [$share($first, 100)], [$share($first, 50), $share($first, 50)]] as $refused) {
            $this->setEvent($event, [...$hourly, 'shares' => $refused], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['shares']]]);
        }
        $this->setEvent($event, [...$hourly, 'shares' => [$share($first, 50), $share($third, 50)]], $as)->assertStatus(400)
            ->assertJsonPath('error.fields.shares', 'Shares can only name the instructors this class had when its attendance was submitted.');
        $this->managed($event, $as)->assertJsonPath('payArrangement.type', null);
        $this->setEvent($event, [...$hourly, 'shares' => [$share($second, 40), $share($first, 60)]], $as)->assertStatus(200)
            ->assertJsonPath('type', 'hourly')->assertJsonPath('amount.amount', 3000)->assertJsonPath('fromCourse', false)->assertJsonPath('sharesEqual', false);
        $this->assertTrue($classes->isTimed($this->fresh($event)), 'Timed once set to the hours taught.');
        $this->assertSame(0, DB::table('event_time_entries')->whereIn('meeting_id', array_map(static fn (EventMeeting $meeting): int => $meeting->id, $this->meetings($event)))->count(), 'Set after it was handed in, it has no times recorded: its scheduled times stand.');

        $this->setCourse($this->courseOf($event), ['type' => 'flat', 'amount' => $this->amount(5000), 'per' => 'class'], $as)->assertStatus(200);
        $this->assertTrue($this->app->make(EventInstructors::class)->set($event, [$third]));
        $shares = $this->managed($event, $as)->assertJsonPath('payArrangement.type', 'hourly')->assertJsonPath('payArrangement.sharesEqual', false)->json('payArrangement.shares');
        $this->assertSame([[$first->public_id, 60], [$second->public_id, 40]], array_map(static fn (array $one): array => [$one['personId'], $one['percent']], $shares));
        $this->setEvent($event, ['type' => 'none', 'shares' => [$share($first, 50), $share($second, 50)]], $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->clearEvent($event, $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->assertSame(0, $this->stored(EventPayArrangement::class)->where('event_id', $event->id)->count(), 'The one set writes what the class keeps, and nothing of its own.');

        $kept = $this->stored(SubmittedPayArrangement::class)->where('event_id', $event->id)->sole();
        try {
            $kept->fillOnce(new PayTerms(PayArrangementType::None), true);
            $this->fail('Its terms are written once.');
        } catch (\LogicException) {
        }
        $row = $this->stored(SubmittedPayShare::class)->where('event_id', $event->id)->orderBy('id')->firstOrFail();
        $row->percent = 1;
        try {
            DB::transaction(static fn (): bool => $row->save());
            $this->fail('A share kept is never changed but by the one set.');
        } catch (AuditPathViolation) {
        }
        $this->expectException(AuditPathViolation::class);
        $this->stored(SubmittedPayArrangement::class)->where('event_id', $event->id)->sole()->delete();
    }

    public function test_the_one_set_without_shares_keeps_the_equal_parts_kept_at_the_submission(): void
    {
        [$event, [$first, $second]] = $this->taughtClass(2);
        [, $as] = $this->payAdmin();
        $this->submitAttendance($event, $first);
        $this->teach($event, [$first, $second, $this->people->withSignIn()]);

        $this->setEvent($event, ['type' => 'perAttendee', 'amount' => $this->amount(800)], $as)->assertStatus(200)->assertJsonPath('sharesEqual', true)
            ->assertJsonPath('shares', [['personId' => $first->public_id, 'name' => $first->display_name, 'percent' => 50], ['personId' => $second->public_id, 'name' => $second->display_name, 'percent' => 50]]);
        $this->assertSame([50, 50], array_map(intval(...), $this->stored(SubmittedPayShare::class)->where('event_id', $event->id)->orderBy('id')->pluck('percent')->all()));
    }

    public function test_the_one_set_of_a_submitted_class_audits_each_kept_share_with_who_set_it_and_the_percent_before_and_after(): void
    {
        [$event, [$first, $second]] = $this->taughtClass(2);
        [$admin, $as] = $this->payAdmin();
        $this->submitAttendance($event, $first);
        $rows = [];
        foreach ($this->stored(SubmittedPayShare::class)->where('event_id', $event->id)->get()->all() as $row) {
            $rows[$row->person_id] = $row->public_id;
        }

        $this->setEvent($event, ['type' => 'flat', 'amount' => $this->amount(20000), 'per' => 'class', 'shares' => [['personId' => $first->public_id, 'percent' => 60], ['personId' => $second->public_id, 'percent' => 40]]], $as)->assertStatus(200);

        foreach ([[$first, 60], [$second, 40]] as [$person, $percent]) {
            $audit = DB::table('audit_entries')->where('record_public_id', $rows[$person->id])->where('action', 'updated')->sole();
            $this->assertSame($admin->public_id, $audit->actor_person_id, 'The entry names who made the set.');
            $changes = array_column(json_decode((string) $audit->changes, true, 8, JSON_THROW_ON_ERROR), null, 'field');
            $this->assertSame([50, $percent], [$changes['percent']['before'], $changes['percent']['after']], 'The entry says the percent before and after.');
        }
    }

    public function test_two_kept_instructors_of_a_class_submitted_with_nothing_set_merged_hold_100_and_the_one_set_gives_it_once(): void
    {
        [$event, [$first, $second]] = $this->taughtClass(2);
        [, $as] = $this->payAdmin();
        $this->submitAttendance($event, $first);
        $holder = $this->app->make(PayShareReferenceHolder::class);

        DB::transaction(static fn (): null => $holder->moveReferences(new PersonMerge($second, $first, null)));

        $this->managed($event, $as)->assertJsonPath('payArrangement.shares', [['personId' => $first->public_id, 'name' => $first->display_name, 'percent' => 100]]);
        $this->setEvent($event, ['type' => 'none', 'shares' => [['personId' => $first->public_id, 'percent' => 100]]], $as)->assertStatus(200)
            ->assertJsonPath('shares', [['personId' => $first->public_id, 'name' => $first->display_name, 'percent' => 100]])->assertJsonPath('sharesEqual', false);
        $this->assertSame([[$first->id, 100], [$first->id, 0]], array_map(static fn (SubmittedPayShare $row): array => [$row->person_id, $row->percent], $this->stored(SubmittedPayShare::class)->where('event_id', $event->id)->orderBy('id')->get()->all()));
    }

    public function test_the_kept_percents_of_a_page_of_submitted_classes_read_in_a_fixed_number_of_statements(): void
    {
        [, $as] = $this->payAdmin();
        $make = function (int $count) use ($as): array {
            $events = [];
            for ($index = 0; $index < $count; $index++) {
                [$event, $people] = $this->taughtClass(2);
                if ($index % 2 === 0) {
                    $this->setCourse($this->courseOf($event), ['type' => 'flat', 'amount' => $this->amount(5000), 'per' => 'class'], $as)->assertStatus(200);
                }
                $this->submitAttendance($event, $people[0]);
                $events[] = $this->fresh($event);
            }

            return $events;
        };
        $three = $make(3);
        $nine = $make(9);
        $reader = $this->app->make(PayArrangementReader::class);
        $timed = $this->app->make(TimedClasses::class);
        $reader->ofEvents($three);

        $this->assertSame($this->statementsOf(static fn (): array => $reader->ofEvents($three)), $this->statementsOf(static fn (): array => $reader->ofEvents($nine)));
        $this->assertSame($this->statementsOf(static fn (): array => $timed->timedOf($three)), $this->statementsOf(static fn (): array => $timed->timedOf($nine)));
        $this->assertCount(2, $reader->ofEvents($nine)[$nine[8]->id]->shares);
    }

    public function test_a_submission_that_fails_after_the_keep_keeps_nothing(): void
    {
        [$event, [$teacher]] = $this->taughtClass();
        [, $as] = $this->payAdmin();
        $this->setCourse($this->courseOf($event), ['type' => 'none'], $as)->assertStatus(200);
        $this->app->make(ClassEndings::class)->register(static fn (): ClassEnding => new FailingClassEnding);
        $this->travelTo($this->meetings($event)[0]->starts_at->addMinutes(30));

        try {
            $this->app->make(AttendanceSubmissions::class)->submit($this->fresh($event), ActedBy::person($teacher));
            $this->fail('The submission fails.');
        } catch (\RuntimeException) {
        }

        $this->travelBack();
        $this->assertNull($this->fresh($event)->attendance_submitted_at);
        $this->assertSame(0, $this->stored(SubmittedPayArrangement::class)->where('event_id', $event->id)->count());
        $this->assertSame(0, $this->stored(SubmittedPayShare::class)->where('event_id', $event->id)->count());
    }

    public function test_a_submission_that_is_refused_keeps_nothing(): void
    {
        [$event, [$teacher]] = $this->taughtClass();
        [, $as] = $this->payAdmin();
        $this->setCourse($this->courseOf($event), ['type' => 'none'], $as)->assertStatus(200);
        [, $asTeacher] = $this->signedIn(person: $teacher);

        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/attendanceSubmission', headers: $asTeacher)->assertStatus(422)->assertJsonPath('error.code', 'lastMeetingNotStarted');

        $this->assertSame(0, $this->stored(SubmittedPayArrangement::class)->where('event_id', $event->id)->count());
        $this->assertSame(0, $this->stored(SubmittedPayShare::class)->where('event_id', $event->id)->count());
        $this->submitAttendance($event, $teacher);
        $this->assertSame('none', $this->stored(SubmittedPayArrangement::class)->where('event_id', $event->id)->sole()->type);
    }

    public function test_a_class_submitted_before_anything_was_kept_is_answered_as_before(): void
    {
        [$set] = $this->taughtClass();
        [$unset] = $this->taughtClass();
        [, $as] = $this->payAdmin();
        $this->setCourse($this->courseOf($set), ['type' => 'perAttendee', 'amount' => $this->amount(500)], $as)->assertStatus(200);
        foreach ([$set, $unset] as $event) {
            $this->submittedWithNothingKept($event);
        }

        $this->setCourse($this->courseOf($set), ['type' => 'perAttendee', 'amount' => $this->amount(600)], $as)->assertStatus(200);
        $this->managed($set, $as)->assertJsonPath('payArrangement.amount.amount', 600)->assertJsonPath('payArrangement.fromCourse', true);
        $this->setEvent($set, ['type' => 'none'], $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->setEvent($unset, ['type' => 'none'], $as)->assertStatus(200);
        $this->setEvent($unset, ['type' => 'flat', 'amount' => $this->amount(100), 'per' => 'class'], $as)->assertStatus(409);
        $this->assertSame(0, $this->stored(SubmittedPayArrangement::class)->whereIn('event_id', [$set->id, $unset->id])->count());
    }

    public function test_the_points_left_over_follow_the_row_keys_whatever_the_names(): void
    {
        [$event, $teaching] = $this->taughtClass(3);
        [, $as] = $this->payAdmin();
        $byKey = $teaching;
        usort($byKey, static fn (Person $one, Person $two): int => $one->id <=> $two->id);
        $percents = fn (): array => array_column($this->managed($event, $as)->assertStatus(200)->json('payArrangement.shares'), 'percent', 'personId');
        $this->assertSame(34, $percents()[$byKey[0]->public_id]);
        $before = $percents();

        foreach ([[$byKey[2], 'Aaron Aardvark'], [$byKey[0], 'Zora Zimmer']] as [$person, $name]) {
            $stored = $this->stored(Person::class)->whereKey($person->id)->sole();
            $stored->display_name = $name;
            DB::transaction(static fn (): bool => $stored->save());
        }

        $after = $percents();
        $this->assertSame($byKey[2]->public_id, array_key_first($after), 'The order shown follows the names.');
        ksort($before);
        ksort($after);
        $this->assertSame($before, $after, 'And no point moves.');
    }

    public function test_a_merge_of_two_instructors_of_one_class_leaves_their_shares_on_the_one_kept(): void
    {
        [$open, [$first, $second]] = $this->taughtClass(2);
        [$submitted, [$third, $fourth]] = $this->taughtClass(2);
        [, $as] = $this->payAdmin();
        $share = static fn (Person $person, int $percent): array => ['personId' => $person->public_id, 'percent' => $percent];
        $this->setEvent($open, ['type' => 'none', 'shares' => [$share($first, 60), $share($second, 40)]], $as)->assertStatus(200);
        $this->setEvent($submitted, ['type' => 'none', 'shares' => [$share($third, 60), $share($fourth, 40)]], $as)->assertStatus(200);
        $this->submitAttendance($submitted, $third);
        $holder = $this->app->make(PayShareReferenceHolder::class);

        DB::transaction(static function () use ($holder, $first, $second, $third, $fourth): void {
            $holder->moveReferences(new PersonMerge($second, $first, null));
            $holder->moveReferences(new PersonMerge($fourth, $third, null));
        });

        $this->assertSame([[$first->id, 100]], array_map(static fn (EventPayShare $row): array => [$row->person_id, $row->percent], $this->stored(EventPayShare::class)->where('event_id', $open->id)->get()->all()));
        $this->assertSame([$third->id, $third->id], array_map(intval(...), $this->stored(SubmittedPayShare::class)->where('event_id', $submitted->id)->orderBy('id')->pluck('person_id')->all()), 'Kept as written, each moved alone.');
        $this->assertTrue($this->app->make(EventInstructors::class)->set($submitted, [$third]));
        $this->managed($submitted, $as)->assertJsonPath('payArrangement.shares', [['personId' => $third->public_id, 'name' => $third->display_name, 'percent' => 100]]);
        $this->assertSame([], AuditedModelCensus::findings([SubmittedPayArrangement::class, SubmittedPayShare::class]));
        $this->assertSame([], AuditedModelCensus::tableFindings(['event_submitted_pay_arrangements', 'event_submitted_pay_shares']));
    }

    public function test_while_the_migration_is_pending_a_submission_keeps_nothing_and_a_class_is_read_as_before(): void
    {
        [$event, [$teacher]] = $this->taughtClass();
        [, $as] = $this->payAdmin();
        $this->setCourse($this->courseOf($event), ['type' => 'hourly', 'amount' => $this->amount(2500), 'hours' => 'taught'], $as)->assertStatus(200);
        $this->submittedWithNothingKept($event);
        $locked = $this->fresh($event);
        $window = $this->app->make(MigrationWindow::class);

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('DROP TABLE event_submitted_pay_shares, event_submitted_pay_arrangements');
            });
            $tables = new PayArrangementTables($this->app->make(ConnectionResolverInterface::class));
            $reader = new PayArrangementReader($tables, $this->app->make(EventInstructors::class));

            (new PayAtSubmission($tables, $reader))->ending($locked, new \DateTimeImmutable);
            $this->assertFalse(Schema::hasTable('event_submitted_pay_arrangements'), 'Nothing asked of a table that is not there.');
            $this->assertSame('hourly', $reader->ofEvents([$locked])[$event->id]->type?->value);
            (new PayShareReferenceHolder($tables))->moveReferences(new PersonMerge($teacher, $this->people->person(), null));
            $this->app->instance(PayArrangementTables::class, $tables);
            $this->managed($event, $as)->assertStatus(200)->assertJsonPath('payArrangement.type', 'hourly');
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(PayArrangementTables::class);
        }
    }

    /**
     * Mark a class's attendance submitted as a class submitted before anything was kept stands: its moment
     * stored, and nothing kept.
     *
     * @param  Event  $event  The class.
     */
    private function submittedWithNothingKept(Event $event): void
    {
        $stored = $this->fresh($event);
        $stored->attendance_submitted_at = $this->meetings($event)[0]->starts_at;
        DB::transaction(static fn (): bool => $stored->save());
    }

    /**
     * A class as it now stands.
     *
     * @param  Event  $event  The class.
     */
    private function fresh(Event $event): Event
    {
        return $this->stored(Event::class)->whereKey($event->id)->sole();
    }
}
