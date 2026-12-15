<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Contracts\Sessions\SessionEnding;
use App\Contracts\Sessions\TimedSessions;
use App\Enums\InstructorPay\PayArrangementType;
use App\Enums\Sessions\SessionRegistration;
use App\Models\InstructorPay\SessionPayArrangement;
use App\Models\InstructorPay\SessionPayShare;
use App\Models\InstructorPay\SubmittedPayArrangement;
use App\Models\InstructorPay\SubmittedPayShare;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\Audit\MigrationWindow;
use App\Services\InstructorPay\PayArrangementReader;
use App\Services\InstructorPay\PayArrangementTables;
use App\Services\InstructorPay\PayAtSubmission;
use App\Services\InstructorPay\PayShareReferenceHolder;
use App\Services\Registrations\AttendanceSubmissions;
use App\Services\Sessions\SessionInstructors;
use App\Support\ActedBy;
use App\Support\Audit\AuditPathViolation;
use App\Support\InstructorPay\PayTerms;
use App\Support\People\PersonMerge;
use App\Support\Sessions\SessionEndings;
use Database\Fixtures\SessionFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\Support\InstructorPay\FailingSessionEnding;

/**
 * What a class keeps of how its instructors are paid when its attendance is submitted (docs/design.md
 * INS-3, INS-4, P7): the terms and the shares in force at that moment, answered from then on whatever its
 * program's arrangement or its instructors later say, and by whether it is timed too; none set kept as none
 * set with the equal parts of who taught it, until the one set such a class is given, which may state their
 * percents and is then kept, each kept share's change audited with who made it; nothing kept by a submission that is
 * refused; nothing kept for a session of an event, since pay is a class's; what is kept never changed, and moved by a merge; a
 * class submitted before anything was kept answered as before; and nothing kept while the migration is
 * pending. The points left over of equal parts follow the people's row keys, whatever their names.
 */
final class SubmittedPayArrangementTest extends InstructorPayTestCase
{
    public function test_a_change_of_the_programs_arrangement_after_the_submission_changes_nothing_of_the_class_nor_whether_it_is_timed(): void
    {
        [$timed, [$teacher]] = $this->taughtClass();
        [$flat, [$other]] = $this->taughtClass();
        [, $as] = $this->payAdmin();
        $this->setProgram($this->programOf($timed), ['type' => 'hourly', 'amount' => $this->amount(2500), 'hours' => 'taught'], $as)->assertStatus(200);
        $this->setProgram($this->programOf($flat), ['type' => 'flat', 'amount' => $this->amount(5000)], $as)->assertStatus(200);
        $this->submitAttendance($timed, $teacher);
        $this->submitAttendance($flat, $other);

        $this->setProgram($this->programOf($timed), ['type' => 'flat', 'amount' => $this->amount(99_999_900)], $as)->assertStatus(200);
        $this->setProgram($this->programOf($flat), ['type' => 'hourly', 'amount' => $this->amount(9000), 'hours' => 'taught'], $as)->assertStatus(200);

        $this->managed($timed, $as)->assertStatus(200)->assertJsonPath('payArrangement.type', 'hourly')->assertJsonPath('payArrangement.amount.amount', 2500)
            ->assertJsonPath('payArrangement.hours', 'taught')->assertJsonPath('payArrangement.per', null)->assertJsonPath('payArrangement.fromProgram', true)
            ->assertJsonPath('payArrangement.sharesEqual', true)->assertJsonPath('payArrangement.shares', [['personId' => $teacher->public_id, 'name' => $teacher->display_name, 'percent' => 100]]);
        $this->managed($flat, $as)->assertJsonPath('payArrangement.type', 'flat')->assertJsonPath('payArrangement.amount.amount', 5000);
        $classes = $this->app->make(TimedSessions::class);
        $this->assertTrue($classes->isTimed($this->fresh($timed)), 'Timed as it was submitted.');
        $this->assertFalse($classes->isTimed($this->fresh($flat)), 'Not timed, as it was submitted.');
        $this->assertSame([$timed->id], $classes->listTimed([$this->fresh($timed), $this->fresh($flat)]));
        $this->setSession($timed, ['type' => 'none'], $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->clearSession($timed, $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
    }

    public function test_an_instructor_named_after_the_submission_changes_nothing_of_the_shares_kept(): void
    {
        [$session, [$first, $second]] = $this->taughtClass(2);
        [, $as] = $this->payAdmin();
        $this->setSession($session, ['type' => 'flat', 'amount' => $this->amount(20000), 'shares' => [['personId' => $first->public_id, 'percent' => 70], ['personId' => $second->public_id, 'percent' => 30]]], $as)->assertStatus(200);
        $this->submitAttendance($session, $first);

        $this->teach($session, [$first, $second, $this->people->withSignIn()]);

        $shares = $this->managed($session, $as)->assertStatus(200)->assertJsonPath('payArrangement.sharesEqual', false)->assertJsonPath('payArrangement.fromProgram', false)->json('payArrangement.shares');
        $this->assertSame([[$first->public_id, 70], [$second->public_id, 30]], array_map(static fn (array $one): array => [$one['personId'], $one['percent']], $shares));
        $this->setSession($session, ['type' => 'flat', 'amount' => $this->amount(20000)], $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->assertSame(2, $this->stored(SubmittedPayShare::class)->where('session_id', $session->id)->count());
    }

    public function test_equal_parts_are_kept_as_they_were_in_force(): void
    {
        [$session, $teaching] = $this->taughtClass(3);
        [, $as] = $this->payAdmin();
        $this->setProgram($this->programOf($session), ['type' => 'perAttendee', 'amount' => $this->amount(800)], $as)->assertStatus(200);
        $before = $this->managed($session, $as)->json('payArrangement');
        $this->submitAttendance($session, $teaching[0]);

        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, [$teaching[0]]));

        $this->assertSame($before, $this->managed($session, $as)->assertJsonPath('payArrangement.sharesEqual', true)->json('payArrangement'));
        $this->assertSame([34, 33, 33], array_map(intval(...), $this->stored(SubmittedPayShare::class)->where('session_id', $session->id)->orderBy('person_id')->pluck('percent')->all()));
    }

    public function test_a_class_submitted_with_nothing_set_keeps_who_taught_it_and_its_one_set_may_state_their_percents(): void
    {
        [$session, [$first, $second]] = $this->taughtClass(2);
        [, $as] = $this->payAdmin();
        $share = static fn (Person $person, int $percent): array => ['personId' => $person->public_id, 'percent' => $percent];
        $this->submitAttendance($session, $first);
        $kept = $this->stored(SubmittedPayArrangement::class)->where('session_id', $session->id)->sole();
        $this->assertNull($kept->keptTerms());
        $classes = $this->app->make(TimedSessions::class);
        $third = $this->people->withSignIn();

        $this->teach($session, [$first, $second, $third]);
        $this->setProgram($this->programOf($session), ['type' => 'hourly', 'amount' => $this->amount(2500), 'hours' => 'taught'], $as)->assertStatus(200);
        $this->managed($session, $as)->assertJsonPath('payArrangement.type', null)->assertJsonPath('payArrangement.fromProgram', false)->assertJsonPath('payArrangement.sharesEqual', true)
            ->assertJsonPath('payArrangement.shares', [['personId' => $first->public_id, 'name' => $first->display_name, 'percent' => 50], ['personId' => $second->public_id, 'name' => $second->display_name, 'percent' => 50]]);
        $this->assertFalse($classes->isTimed($this->fresh($session)), 'A program\'s later arrangement never flows into a class already submitted.');
        $this->clearSession($session, $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');

        $hourly = ['type' => 'hourly', 'amount' => $this->amount(3000), 'hours' => 'taught'];
        foreach ([[$share($first, 50), $share($second, 30), $share($third, 20)], [$share($first, 100)], [$share($first, 50), $share($first, 50)]] as $refused) {
            $this->setSession($session, [...$hourly, 'shares' => $refused], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['shares']]]);
        }
        $this->setSession($session, [...$hourly, 'shares' => [$share($first, 50), $share($third, 50)]], $as)->assertStatus(400)
            ->assertJsonPath('error.fields.shares', 'Shares can only name the instructors this class had when its attendance was submitted.');
        $this->managed($session, $as)->assertJsonPath('payArrangement.type', null);
        $this->setSession($session, [...$hourly, 'shares' => [$share($second, 40), $share($first, 60)]], $as)->assertStatus(200)
            ->assertJsonPath('type', 'hourly')->assertJsonPath('amount.amount', 3000)->assertJsonPath('fromProgram', false)->assertJsonPath('sharesEqual', false);
        $this->assertTrue($classes->isTimed($this->fresh($session)), 'Timed once set to the hours taught.');
        $this->assertSame(0, DB::table('time_entries')->where('session_id', $session->id)->count(), 'Set after it was handed in, it has no times recorded: its scheduled times stand.');

        $this->setProgram($this->programOf($session), ['type' => 'flat', 'amount' => $this->amount(5000)], $as)->assertStatus(200);
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, [$third]));
        $shares = $this->managed($session, $as)->assertJsonPath('payArrangement.type', 'hourly')->assertJsonPath('payArrangement.sharesEqual', false)->json('payArrangement.shares');
        $this->assertSame([[$first->public_id, 60], [$second->public_id, 40]], array_map(static fn (array $one): array => [$one['personId'], $one['percent']], $shares));
        $this->setSession($session, ['type' => 'none', 'shares' => [$share($first, 50), $share($second, 50)]], $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->clearSession($session, $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->assertSame(0, $this->stored(SessionPayArrangement::class)->where('session_id', $session->id)->count(), 'The one set writes what the class keeps, and nothing of its own.');

        $kept = $this->stored(SubmittedPayArrangement::class)->where('session_id', $session->id)->sole();
        try {
            $kept->fillOnce(new PayTerms(PayArrangementType::None), true);
            $this->fail('Its terms are written once.');
        } catch (\LogicException) {
        }
        $row = $this->stored(SubmittedPayShare::class)->where('session_id', $session->id)->orderBy('id')->firstOrFail();
        $row->percent = 1;
        try {
            DB::transaction(static fn (): bool => $row->save());
            $this->fail('A share kept is never changed but by the one set.');
        } catch (AuditPathViolation) {
        }
        $this->expectException(AuditPathViolation::class);
        $this->stored(SubmittedPayArrangement::class)->where('session_id', $session->id)->sole()->delete();
    }

    public function test_the_one_set_without_shares_keeps_the_equal_parts_kept_at_the_submission(): void
    {
        [$session, [$first, $second]] = $this->taughtClass(2);
        [, $as] = $this->payAdmin();
        $this->submitAttendance($session, $first);
        $this->teach($session, [$first, $second, $this->people->withSignIn()]);

        $this->setSession($session, ['type' => 'perAttendee', 'amount' => $this->amount(800)], $as)->assertStatus(200)->assertJsonPath('sharesEqual', true)
            ->assertJsonPath('shares', [['personId' => $first->public_id, 'name' => $first->display_name, 'percent' => 50], ['personId' => $second->public_id, 'name' => $second->display_name, 'percent' => 50]]);
        $this->assertSame([50, 50], array_map(intval(...), $this->stored(SubmittedPayShare::class)->where('session_id', $session->id)->orderBy('id')->pluck('percent')->all()));
    }

    public function test_the_one_set_of_a_submitted_class_audits_each_kept_share_with_who_set_it_and_the_percent_before_and_after(): void
    {
        [$session, [$first, $second]] = $this->taughtClass(2);
        [$admin, $as] = $this->payAdmin();
        $this->submitAttendance($session, $first);
        $rows = [];
        foreach ($this->stored(SubmittedPayShare::class)->where('session_id', $session->id)->get()->all() as $row) {
            $rows[$row->person_id] = $row->public_id;
        }

        $this->setSession($session, ['type' => 'flat', 'amount' => $this->amount(20000), 'shares' => [['personId' => $first->public_id, 'percent' => 60], ['personId' => $second->public_id, 'percent' => 40]]], $as)->assertStatus(200);

        foreach ([[$first, 60], [$second, 40]] as [$person, $percent]) {
            $audit = DB::table('audit_entries')->where('record_public_id', $rows[$person->id])->where('action', 'updated')->sole();
            $this->assertSame($admin->public_id, $audit->actor_person_id, 'The entry names who made the set.');
            $changes = array_column(json_decode((string) $audit->changes, true, 8, JSON_THROW_ON_ERROR), null, 'field');
            $this->assertSame([50, $percent], [$changes['percent']['before'], $changes['percent']['after']], 'The entry says the percent before and after.');
        }
    }

    public function test_two_kept_instructors_of_a_class_submitted_with_nothing_set_merged_hold_100_and_the_one_set_gives_it_once(): void
    {
        [$session, [$first, $second]] = $this->taughtClass(2);
        [, $as] = $this->payAdmin();
        $this->submitAttendance($session, $first);
        $holder = $this->app->make(PayShareReferenceHolder::class);

        DB::transaction(static fn (): null => $holder->moveReferences(new PersonMerge($second, $first, null)));

        $this->managed($session, $as)->assertJsonPath('payArrangement.shares', [['personId' => $first->public_id, 'name' => $first->display_name, 'percent' => 100]]);
        $this->setSession($session, ['type' => 'none', 'shares' => [['personId' => $first->public_id, 'percent' => 100]]], $as)->assertStatus(200)
            ->assertJsonPath('shares', [['personId' => $first->public_id, 'name' => $first->display_name, 'percent' => 100]])->assertJsonPath('sharesEqual', false);
        $this->assertSame([[$first->id, 100], [$first->id, 0]], array_map(static fn (SubmittedPayShare $row): array => [$row->person_id, $row->percent], $this->stored(SubmittedPayShare::class)->where('session_id', $session->id)->orderBy('id')->get()->all()));
    }

    public function test_the_kept_percents_of_a_page_of_submitted_classes_read_in_a_fixed_number_of_statements(): void
    {
        [, $as] = $this->payAdmin();
        $make = function (int $count) use ($as): array {
            $sessions = [];
            for ($index = 0; $index < $count; $index++) {
                [$session, $people] = $this->taughtClass(2);
                if ($index % 2 === 0) {
                    $this->setProgram($this->programOf($session), ['type' => 'flat', 'amount' => $this->amount(5000)], $as)->assertStatus(200);
                }
                $this->submitAttendance($session, $people[0]);
                $sessions[] = $this->fresh($session);
            }

            return $sessions;
        };
        $three = $make(3);
        $nine = $make(9);
        $reader = $this->app->make(PayArrangementReader::class);
        $timed = $this->app->make(TimedSessions::class);
        $reader->ofSessions($three);

        $this->assertSame($this->statementsOf(static fn (): array => $reader->ofSessions($three)), $this->statementsOf(static fn (): array => $reader->ofSessions($nine)));
        $this->assertSame($this->statementsOf(static fn (): array => $timed->listTimed($three)), $this->statementsOf(static fn (): array => $timed->listTimed($nine)));
        $this->assertCount(2, $reader->ofSessions($nine)[$nine[8]->id]->shares);
    }

    public function test_a_submission_that_fails_after_the_keep_keeps_nothing(): void
    {
        [$session, [$teacher]] = $this->taughtClass();
        [, $as] = $this->payAdmin();
        $this->setProgram($this->programOf($session), ['type' => 'none'], $as)->assertStatus(200);
        $this->app->make(SessionEndings::class)->register(static fn (): SessionEnding => new FailingSessionEnding);
        $this->travelTo($session->starts_at->addMinutes(30));

        try {
            $this->app->make(AttendanceSubmissions::class)->submit($this->fresh($session), ActedBy::person($teacher));
            $this->fail('The submission fails.');
        } catch (\RuntimeException) {
        }

        $this->travelBack();
        $this->assertNull($this->fresh($session)->attendance_submitted_at);
        $this->assertSame(0, $this->stored(SubmittedPayArrangement::class)->where('session_id', $session->id)->count());
        $this->assertSame(0, $this->stored(SubmittedPayShare::class)->where('session_id', $session->id)->count());
    }

    public function test_a_submission_that_is_refused_keeps_nothing(): void
    {
        [$session, [$teacher]] = $this->taughtClass();
        [, $as] = $this->payAdmin();
        $this->setProgram($this->programOf($session), ['type' => 'none'], $as)->assertStatus(200);
        [, $asTeacher] = $this->signedIn(person: $teacher);

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $asTeacher)->assertStatus(422)->assertJsonPath('error.code', 'sessionNotStarted');

        $this->assertSame(0, $this->stored(SubmittedPayArrangement::class)->where('session_id', $session->id)->count());
        $this->assertSame(0, $this->stored(SubmittedPayShare::class)->where('session_id', $session->id)->count());
        $this->submitAttendance($session, $teacher);
        $this->assertSame('none', $this->stored(SubmittedPayArrangement::class)->where('session_id', $session->id)->sole()->type);
    }

    public function test_a_class_submitted_before_anything_was_kept_is_answered_as_before(): void
    {
        [$set] = $this->taughtClass();
        [$unset] = $this->taughtClass();
        [, $as] = $this->payAdmin();
        $this->setProgram($this->programOf($set), ['type' => 'perAttendee', 'amount' => $this->amount(500)], $as)->assertStatus(200);
        foreach ([$set, $unset] as $session) {
            $this->submittedWithNothingKept($session);
        }

        $this->setProgram($this->programOf($set), ['type' => 'perAttendee', 'amount' => $this->amount(600)], $as)->assertStatus(200);
        $this->managed($set, $as)->assertJsonPath('payArrangement.amount.amount', 600)->assertJsonPath('payArrangement.fromProgram', true);
        $this->setSession($set, ['type' => 'none'], $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->setSession($unset, ['type' => 'none'], $as)->assertStatus(200);
        $this->setSession($unset, ['type' => 'flat', 'amount' => $this->amount(100)], $as)->assertStatus(409);
        $this->assertSame(0, $this->stored(SubmittedPayArrangement::class)->whereIn('session_id', [$set->id, $unset->id])->count());
    }

    public function test_the_points_left_over_follow_the_row_keys_whatever_the_names(): void
    {
        [$session, $teaching] = $this->taughtClass(3);
        [, $as] = $this->payAdmin();
        $byKey = $teaching;
        usort($byKey, static fn (Person $one, Person $two): int => $one->id <=> $two->id);
        $percents = fn (): array => array_column($this->managed($session, $as)->assertStatus(200)->json('payArrangement.shares'), 'percent', 'personId');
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
        $this->setSession($open, ['type' => 'none', 'shares' => [$share($first, 60), $share($second, 40)]], $as)->assertStatus(200);
        $this->setSession($submitted, ['type' => 'none', 'shares' => [$share($third, 60), $share($fourth, 40)]], $as)->assertStatus(200);
        $this->submitAttendance($submitted, $third);
        $holder = $this->app->make(PayShareReferenceHolder::class);

        DB::transaction(static function () use ($holder, $first, $second, $third, $fourth): void {
            $holder->moveReferences(new PersonMerge($second, $first, null));
            $holder->moveReferences(new PersonMerge($fourth, $third, null));
        });

        $this->assertSame([[$first->id, 100]], array_map(static fn (SessionPayShare $row): array => [$row->person_id, $row->percent], $this->stored(SessionPayShare::class)->where('session_id', $open->id)->get()->all()));
        $this->assertSame([$third->id, $third->id], array_map(intval(...), $this->stored(SubmittedPayShare::class)->where('session_id', $submitted->id)->orderBy('id')->pluck('person_id')->all()), 'Kept as written, each moved alone.');
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($submitted, [$third]));
        $this->managed($submitted, $as)->assertJsonPath('payArrangement.shares', [['personId' => $third->public_id, 'name' => $third->display_name, 'percent' => 100]]);
        $this->assertSame([], AuditedModelCensus::findings([SubmittedPayArrangement::class, SubmittedPayShare::class]));
        $this->assertSame([], AuditedModelCensus::tableFindings(['session_submitted_pay_arrangements', 'session_submitted_pay_shares']));
    }

    public function test_a_session_of_an_event_keeps_nothing_of_pay_at_its_ending(): void
    {
        $event = $this->sessions->event('Open night', [$this->category], SessionFixture::area($this->ground->area()), $this->at(3), ['registration' => SessionRegistration::None]);
        $this->teach($event, [$this->people->withSignIn()]);

        DB::transaction(function () use ($event): void {
            $this->app->make(PayAtSubmission::class)->recordEnding($this->fresh($event), new \DateTimeImmutable);
        });

        $this->assertSame(0, $this->stored(SubmittedPayArrangement::class)->where('session_id', $event->id)->count(), 'Pay is a class\'s.');
        $this->assertSame(0, $this->stored(SubmittedPayShare::class)->where('session_id', $event->id)->count());
    }

    public function test_while_the_migration_is_pending_a_submission_keeps_nothing_and_a_class_is_read_as_before(): void
    {
        [$session, [$teacher]] = $this->taughtClass();
        [, $as] = $this->payAdmin();
        $this->setProgram($this->programOf($session), ['type' => 'hourly', 'amount' => $this->amount(2500), 'hours' => 'taught'], $as)->assertStatus(200);
        $this->submittedWithNothingKept($session);
        $locked = $this->fresh($session);
        $window = $this->app->make(MigrationWindow::class);

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('DROP TABLE session_submitted_pay_shares, session_submitted_pay_arrangements');
            });
            $tables = new PayArrangementTables($this->app->make(ConnectionResolverInterface::class));
            $reader = new PayArrangementReader($tables, $this->app->make(SessionInstructors::class));

            (new PayAtSubmission($tables, $reader))->recordEnding($locked, new \DateTimeImmutable);
            $this->assertFalse(Schema::hasTable('session_submitted_pay_arrangements'), 'Nothing asked of a table that is not there.');
            $this->assertSame('hourly', $reader->ofSessions([$locked])[$session->id]->type?->value);
            (new PayShareReferenceHolder($tables))->moveReferences(new PersonMerge($teacher, $this->people->person(), null));
            $this->swap(PayArrangementTables::class, $tables);
            $this->managed($session, $as)->assertStatus(200)->assertJsonPath('payArrangement.type', 'hourly');
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(PayArrangementTables::class);
        }
    }

    /**
     * Mark a session's attendance submitted as a class submitted before anything was kept stands: its moment
     * stored, and nothing kept.
     *
     * @param  Session  $session  The class.
     */
    private function submittedWithNothingKept(Session $session): void
    {
        $stored = $this->fresh($session);
        $stored->attendance_submitted_at = $session->starts_at;
        DB::transaction(static fn (): bool => $stored->save());
    }

    /**
     * A class as it now stands.
     *
     * @param  Session  $session  The class.
     */
    private function fresh(Session $session): Session
    {
        return $this->stored(Session::class)->whereKey($session->id)->sole();
    }
}
