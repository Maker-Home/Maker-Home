<?php

declare(strict_types=1);

namespace Tests\Feature\PeopleSets;

use App\Contracts\Certifications\CertificationRepository;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Programs\ProgramInstructors;
use App\Services\Programs\Programs;
use App\Services\Registrations\AttendanceSubmissions;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\Completions;
use App\Services\Sessions\SessionRepository;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationDetails;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Refusal;
use App\Support\Sessions\ProgramDetails;
use Carbon\CarbonImmutable;
use Database\Fixtures\ProgramFixture;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Registrations\RegistrationsTestCase;

/**
 * The four sets of people a computed list, a page and a directory sync follow beside the four of
 * membership and roles (docs/design.md MSG-3, CNT-1, CERT-6, CERT-11, AGE-8, SLK-12): the holders of one
 * certification, the people registered for one session, the instructors, and the people who completed one
 * program. Each is asked who is in it now and at a moment, whether it can be chosen with a record, and the
 * name of the record it names.
 */
final class ComputedPeopleSetsTest extends RegistrationsTestCase
{
    private PeopleSets $sets;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->sets = $this->app->make(PeopleSets::class);
    }

    public function test_the_eight_sets_are_registered(): void
    {
        $this->assertSame(PeopleSetKey::cases(), $this->sets->keys());
    }

    public function test_the_holders_of_a_certification_are_those_whose_holding_counts(): void
    {
        $certification = $this->certification(10);
        $lapsed = $this->people->person();
        $this->travelTo($this->today->subDays(40)->setTime(12, 0));
        $this->grant($lapsed, $certification);
        $this->travelBack();
        $current = $this->people->person();
        $this->grant($current, $certification);
        $revoked = $this->people->person();
        $this->grant($revoked, $certification);
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $revoked->id)->sole();
        DB::transaction(fn (): CertificationHolding => $this->app->make(CertificationHoldings::class)->revoke($holding, ActedBy::system(), 'Unsafe at the machine.'));
        $set = new PeopleSetChoice(PeopleSetKey::CertificationHolders, $certification->public_id);
        $now = CarbonImmutable::now()->toDateTimeImmutable();

        $this->assertSame([$current->id], self::keys($this->sets->people($set)));
        $this->assertSame([true, false, false], [$this->sets->contains($set, $current, $now), $this->sets->contains($set, $lapsed, $now), $this->sets->contains($set, $revoked, $now)]);
        $this->assertTrue($this->sets->contains($set, $lapsed, $now->modify('-35 days')), 'The lapsed holding counted when it was new.');
        $this->assertSame($certification->name, $this->sets->recordName($set));
    }

    public function test_a_certification_is_chosen_while_it_is_on_record_and_not_deleted(): void
    {
        $certification = $this->certification(null);
        $deleted = $this->certification(null);
        $this->assertInstanceOf(Certification::class, $this->app->make(Certifications::class)->delete($deleted));

        $this->assertTrue($this->sets->choosable(new PeopleSetChoice(PeopleSetKey::CertificationHolders, $certification->public_id)));
        $this->assertFalse($this->sets->choosable(new PeopleSetChoice(PeopleSetKey::CertificationHolders, $deleted->public_id)));
        $this->assertFalse($this->sets->choosable(new PeopleSetChoice(PeopleSetKey::CertificationHolders, $this->unknownId()->value)));
    }

    public function test_the_people_registered_for_an_event_are_those_confirmed_with_the_guardians_of_a_minor(): void
    {
        $session = $this->sessionWithAgeLines([], $this->at(10));
        $registered = $this->member();
        $this->registrations->registered($session, $registered);
        $admin = $this->people->withSignIn();
        $byAdmin = $this->member();
        $this->registrations->byAdmin($session, $byAdmin, $admin);
        $canceled = $this->member();
        $seat = $this->registrations->registered($session, $canceled)->registrations[0];
        $registeredAt = CarbonImmutable::now()->toDateTimeImmutable();
        $this->travelTo($this->today->setTime(12, 5));
        $this->registrations->canceled($seat, $canceled);
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(12);
        $this->registrations->registered($session, $child, [], $guardian);
        $set = new PeopleSetChoice(PeopleSetKey::SessionRegistrants, $session->public_id);
        $now = CarbonImmutable::now()->toDateTimeImmutable();

        $people = self::keys($this->sets->people($set));
        sort($people);
        $expected = [$registered->id, $byAdmin->id, $child->id, $guardian->id];
        sort($expected);
        $this->assertSame($expected, $people, 'The admin who registered a person and the person canceled are not in it.');
        $this->assertSame([true, true, false, false], [$this->sets->contains($set, $child, $now), $this->sets->contains($set, $guardian, $now), $this->sets->contains($set, $canceled, $now), $this->sets->contains($set, $admin, $now)]);
        $this->assertTrue($this->sets->contains($set, $canceled, $registeredAt), 'The person canceled was registered before the cancel.');
        $this->assertSame('Sample class for ages', $this->sets->recordName($set));
    }

    public function test_a_registrant_who_has_turned_18_is_reached_alone_and_their_former_guardian_is_not(): void
    {
        $session = $this->sessionWithAgeLines([], $this->at(10));
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(17);
        $this->registrations->registered($session, $child, [], $guardian);
        $set = new PeopleSetChoice(PeopleSetKey::SessionRegistrants, $session->public_id);
        $this->assertContains($guardian->id, self::keys($this->sets->people($set)), 'While the registrant is under 18 their guardian is reached too.');

        $this->travelTo($this->today->addDays(370)->setTime(12, 0));
        $now = CarbonImmutable::now()->toDateTimeImmutable();

        $this->assertSame([$child->id], self::keys($this->sets->people($set)));
        $this->assertSame([true, false], [$this->sets->contains($set, $child, $now), $this->sets->contains($set, $guardian, $now)]);
    }

    public function test_an_event_is_chosen_while_it_is_on_record_and_not_canceled(): void
    {
        $session = $this->sessionWithAgeLines([], $this->at(10));
        $canceled = $this->sessionWithAgeLines([], $this->at(12));
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($canceled, 'The room is closed.'));

        $this->assertTrue($this->sets->choosable(new PeopleSetChoice(PeopleSetKey::SessionRegistrants, $session->public_id)));
        $this->assertFalse($this->sets->choosable(new PeopleSetChoice(PeopleSetKey::SessionRegistrants, $canceled->public_id)));
        $this->assertFalse($this->sets->choosable(new PeopleSetChoice(PeopleSetKey::SessionRegistrants, $this->unknownId()->value)));
    }

    public function test_the_instructors_are_those_on_the_list_of_a_program_not_retired(): void
    {
        $programs = $this->app->make(ProgramFixture::class);
        $instructors = $this->app->make(ProgramInstructors::class);
        $teaching = $programs->forMembers();
        $retired = $programs->forMembers();
        $teacher = $this->people->person();
        $ofRetired = $this->people->person();
        $notOnAList = $this->people->person();
        $this->assertTrue($instructors->add(null, $teaching, $teacher));
        $this->assertTrue($instructors->add(null, $retired, $ofRetired));
        $before = CarbonImmutable::now()->toDateTimeImmutable();
        $this->travelTo($this->today->setTime(12, 5));
        DB::transaction(fn (): Program => $this->app->make(Programs::class)->retire($this->stored(Program::class)->whereKey($retired->id)->firstOrFail()));
        $set = new PeopleSetChoice(PeopleSetKey::Instructors);
        $now = CarbonImmutable::now()->addMinute()->toDateTimeImmutable();

        $people = self::keys($this->sets->people($set));
        $this->assertContains($teacher->id, $people);
        $this->assertNotContains($ofRetired->id, $people, 'The instructor of a retired program alone is not in it.');
        $this->assertNotContains($notOnAList->id, $people);
        $this->assertSame([true, false, false], [$this->sets->contains($set, $teacher, $now), $this->sets->contains($set, $ofRetired, $now), $this->sets->contains($set, $notOnAList, $now)]);
        $this->assertTrue($this->sets->contains($set, $ofRetired, $before), 'Before the program was retired its instructor was in it.');
        $this->assertTrue($this->sets->choosable($set));
        $this->assertNull($this->sets->recordName($set));
    }

    public function test_the_people_who_completed_a_program_are_those_whose_completion_took_effect_at_submission(): void
    {
        $program = $this->ground->membersProgram($this->money(0));
        $session = $this->sessions->membersClass($this->ground->area(), $this->category, $program, $this->at(3));
        $completer = $this->member();
        $completed = $this->registrations->registered($session, $completer)->registrations[0];
        $other = $this->ground->membersProgram($this->money(0));
        $otherSession = $this->sessions->membersClass($this->ground->area(), $this->category, $other, $this->at(3));
        $ofOther = $this->member();
        $completedOther = $this->registrations->registered($otherSession, $ofOther)->registrations[0];
        $set = new PeopleSetChoice(PeopleSetKey::CompletedProgram, $this->programRecord($program)->public_id);
        $admin = $this->people->withSignIn();

        $this->markCompleted($session, $completed, $admin);
        $marked = CarbonImmutable::now()->toDateTimeImmutable();
        $this->assertSame([], $this->sets->people($set), 'A mark before submission is not a completion.');
        $this->markCompleted($otherSession, $completedOther, $admin);
        $this->travelTo(CarbonImmutable::now()->addMinutes(5));
        $this->assertInstanceOf(Session::class, $this->app->make(AttendanceSubmissions::class)->submit($session, ActedBy::person($admin)));
        $this->assertInstanceOf(Session::class, $this->app->make(AttendanceSubmissions::class)->submit($otherSession, ActedBy::person($admin)));
        $now = CarbonImmutable::now()->toDateTimeImmutable();

        $this->assertSame([$completer->id], self::keys($this->sets->people($set)), 'Who completed another program is not in it.');
        $this->assertSame([true, false], [$this->sets->contains($set, $completer, $now), $this->sets->contains($set, $ofOther, $now)]);
        $this->assertFalse($this->sets->contains($set, $completer, $marked), 'Before the submission they were not in it.');
        $this->assertSame($this->programRecord($program)->name, $this->sets->recordName($set));

        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Completions::class)->clear($completed, ActedBy::person($admin), true));
        $this->assertNull($this->stored(Registration::class)->whereKey($completed->id)->sole()->completed_at);
        $this->assertSame([], self::keys($this->sets->people($set)), 'A mark cleared after submission takes them off it.');
    }

    public function test_a_program_is_chosen_while_it_is_on_record_and_not_retired(): void
    {
        $program = $this->programRecord($this->ground->membersProgram($this->money(0)));
        $retired = $this->programRecord($this->ground->membersProgram($this->money(0), retired: true));

        $this->assertTrue($this->sets->choosable(new PeopleSetChoice(PeopleSetKey::CompletedProgram, $program->public_id)));
        $this->assertFalse($this->sets->choosable(new PeopleSetChoice(PeopleSetKey::CompletedProgram, $retired->public_id)));
        $this->assertFalse($this->sets->choosable(new PeopleSetChoice(PeopleSetKey::CompletedProgram, $this->unknownId()->value)));
    }

    public function test_the_people_who_completed_a_program_are_read_in_a_fixed_number_of_statements(): void
    {
        $program = $this->ground->membersProgram($this->money(0), 6);
        $admin = $this->people->withSignIn();
        $this->classCompletedBy($program, 1, $admin);
        $set = new PeopleSetChoice(PeopleSetKey::CompletedProgram, $this->programRecord($program)->public_id);
        $one = $this->statementsOfPeople($set, 1);
        $this->classCompletedBy($program, 4, $admin);

        $this->assertSame($one, $this->statementsOfPeople($set, 1 + 4), 'Five people cost what one does.');
    }

    /**
     * Mark a registration completed in its class, checked in, before its attendance is submitted.
     *
     * @param  Session  $session  The class.
     * @param  Registration  $registration  The registration.
     * @param  Person  $admin  The admin who marks it.
     */
    private function markCompleted(Session $session, Registration $registration, Person $admin): void
    {
        if (CarbonImmutable::now() < CarbonImmutable::instance($session->starts_at)->addMinutes(30)) {
            $this->travelTo(CarbonImmutable::instance($session->starts_at)->addMinutes(30));
        }
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(CheckIns::class)->checkIn($session, $registration, false, true, ActedBy::system()));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Completions::class)->set($registration, null, ActedBy::person($admin), true));
    }

    /**
     * A session of a program some members register for and complete, with its attendance submitted.
     *
     * @param  ProgramDetails  $program  The program.
     * @param  int  $count  How many complete it.
     * @param  Person  $admin  The admin who marks and submits.
     */
    private function classCompletedBy(ProgramDetails $program, int $count, Person $admin): void
    {
        $this->travelBack();
        $session = $this->sessions->membersClass($this->ground->area(), $this->category, $program, $this->at(3));
        $registrations = [];
        foreach (range(1, $count) as $ignored) {
            $registrations[] = $this->registrations->registered($session, $this->member())->registrations[0];
        }
        foreach ($registrations as $registration) {
            $this->markCompleted($session, $registration, $admin);
        }
        $this->assertInstanceOf(Session::class, $this->app->make(AttendanceSubmissions::class)->submit($session, ActedBy::person($admin)));
    }

    /**
     * The statements a read of everyone in a set makes, checking how many it gives.
     *
     * @param  PeopleSetChoice  $set  The set.
     * @param  int  $expected  How many people it should give.
     */
    private function statementsOfPeople(PeopleSetChoice $set, int $expected): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $people = $this->sets->people($set);
        $statements = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertCount($expected, $people);

        return $statements;
    }

    /**
     * The record of a program.
     *
     * @param  ProgramDetails  $details  The program.
     */
    private function programRecord(ProgramDetails $details): Program
    {
        $program = $this->app->make(Programs::class)->record($details->id);
        $this->assertInstanceOf(Program::class, $program);

        return $program;
    }

    /**
     * A certification granted by hand, made through the part.
     *
     * @param  ?int  $validityDays  How many days a period lasts; null for one that never expires.
     */
    private function certification(?int $validityDays): Certification
    {
        return DB::transaction(fn (): Certification => $this->app->make(Certifications::class)->create(new CertificationDetails('Certification '.bin2hex(random_bytes(4)), '', null, $validityDays, 0, 0, [RenewalMethod::Grant], null, null)));
    }

    /**
     * Grant a person a certification by hand, as the certifications part grants it to another part.
     *
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     */
    private function grant(Person $person, Certification $certification): void
    {
        $grants = $this->app->make(CertificationRepository::class);
        $this->assertTrue(DB::transaction(fn (): mixed => $grants->grant(null, $person, $grants->findForUpdate($certification->id) ?? $certification)));
    }

    /**
     * The row keys of some people.
     *
     * @param  list<Person>  $people  The people.
     * @return list<int>
     */
    private static function keys(array $people): array
    {
        return array_map(static fn (Person $person): int => $person->id, $people);
    }
}
