<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Contracts\Certifications\CertificationRepository;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Courses\Course;
use App\Models\Documents\Document;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Registrations\Registration;
use App\Services\Agreements\AskedAgreements;
use App\Services\Agreements\PersonAgreementsInclude;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Courses\CourseInstructors;
use App\Services\Courses\Courses;
use App\Services\Documents\AttachedDocuments;
use App\Services\Documents\DocumentRepository;
use App\Services\Events\EventInstructors;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Registrations\AttendanceSubmissions;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\Completions;
use App\Support\ActedBy;
use App\Support\Api\PageRequest;
use App\Support\Certifications\CertificationDetails;
use App\Support\Documents\DocumentChange;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\DocumentFixture;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Registrations\RegistrationsTestCase;
use Tests\Support\FakeActorContext;

/**
 * Whom an agreement is asked of (docs/design.md AGR-4, CNT-7, P6): whoever may read it as its audience, read as
 * a document's audience is read, the holders of a certification while it can still be renewed included, and a
 * person not on record only what is for everyone. One person at a moment and a batch answer alike, a batch in a
 * fixed number of statements however many people, and a narrowed or widened audience is read at the next ask,
 * since nothing is kept.
 */
final class AskedAgreementsTest extends RegistrationsTestCase
{
    /** Days a certification is valid. */
    private const int VALIDITY_DAYS = 30;

    /** Days before the end of validity that renewal opens. */
    private const int RENEWAL_OPENS_DAYS = 5;

    /** Days after the end of validity a certification can still be renewed. */
    private const int RENEWABLE_DAYS = 10;

    private AskedAgreements $asked;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->asked = $this->app->make(AskedAgreements::class);
    }

    public function test_each_agreement_is_asked_of_whoever_may_read_it_one_person_and_a_batch_alike(): void
    {
        $documents = $this->app->make(DocumentFixture::class);
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Stewards '.$this->ids->next()->value, []));
        $certification = $this->certification();
        $courseDetails = $this->ground->twoPriceCourse($this->money(3000), $this->money(4500), $this->money(800));
        $class = $this->events->twoPriceClass($this->ground->area(), $this->category, $courseDetails, $this->at(10));
        $agreements = [
            'everyone' => $documents->document(),
            'role' => $documents->document(new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id)),
            'certification' => $documents->document(new PeopleSetChoice(PeopleSetKey::CertificationHolders, $certification->public_id)),
            'members' => $documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding)),
            'course' => $documents->document(new PeopleSetChoice(PeopleSetKey::CourseRegistrants)),
            'completers' => $documents->document(new PeopleSetChoice(PeopleSetKey::CompletedCourse, $courseDetails->id)),
        ];
        $course = $this->app->make(Courses::class)->record($courseDetails->id);
        $this->assertInstanceOf(Course::class, $course);
        $this->assertNull(DB::transaction(fn (): mixed => $this->app->make(AttachedDocuments::class)->setOnCourse($course, [$agreements['course']])));

        $admin = $this->people->withSignIn();
        $member = $this->member(null);
        $nonmember = $this->people->person();
        $roleHolder = $this->people->person();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($roleHolder, $role, null, ActedBy::system()));
        $current = $this->holderSince($certification, 0);
        $renewable = $this->holderSince($certification, self::VALIDITY_DAYS + 3);
        $lapsed = $this->holderSince($certification, self::VALIDITY_DAYS + self::RENEWABLE_DAYS);
        $registered = $this->member(null);
        $this->registrations->byAdmin($class, $registered, $admin);
        $canceled = $this->member(null);
        $this->registrations->canceled($this->registrations->byAdmin($class, $canceled, $admin), $canceled);
        $instructor = $this->app->make(EventInstructors::class)->of([$class])[$class->id][0];
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(17);
        $this->registrations->byAdmin($class, $minor, $admin);
        // Each person, and the agreements asked of them beside the one for everyone.
        $cases = [
            'a member' => [$member, ['members']],
            'a nonmember' => [$nonmember, []],
            'a holder of the role' => [$roleHolder, ['role']],
            'a holder of the certification' => [$current, ['certification']],
            'a holder who can still renew' => [$renewable, ['certification']],
            'a holder whose certification lapsed' => [$lapsed, []],
            'a registrant of the course' => [$registered, ['members', 'course']],
            'a registrant who canceled' => [$canceled, ['members']],
            'an instructor of the course' => [$instructor, ['course']],
            'the guardian of a registrant under 18' => [$guardian, ['course']],
        ];
        $now = CarbonImmutable::now()->toDateTimeImmutable();
        $all = array_values($agreements);
        $batch = $this->asked->ofEach(array_map(static fn (array $case): Person => $case[0], array_values($cases)), $all);

        foreach ($cases as $who => [$person, $names]) {
            $expected = ['everyone', ...$names];
            $this->assertSame($expected, $this->names($agreements, $this->asked->of($person, $all, $now)), "{$who}, one at a moment.");
            $this->assertSame($expected, $this->names($agreements, array_values(array_filter($all, static fn (Document $agreement): bool => $batch[$person->id][$agreement->id]))), "{$who}, in a batch.");
        }
        $this->assertSame(['everyone'], $this->names($agreements, $this->asked->of(null, $all, $now)), 'A person not on record is asked only what is for everyone.');
    }

    public function test_a_completer_who_left_the_set_by_a_removing_certification_is_not_asked_unless_they_teach_the_course(): void
    {
        $courseDetails = $this->ground->twoPriceCourse($this->money(0), $this->money(0), $this->money(0));
        $course = $this->app->make(Courses::class)->record($courseDetails->id);
        $this->assertInstanceOf(Course::class, $course);
        // The class asks nothing to be signed, so each check-in is made at once.
        DB::transaction(static function () use ($course): void {
            $course->agreements_asked = false;
            $course->save();
        });
        $class = $this->events->twoPriceClass($this->ground->area(), $this->category, $courseDetails, $this->at(2));
        $admin = $this->people->withSignIn();
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $class->id)->sole();
        $this->assertInstanceOf(EventMeeting::class, $meeting);
        $people = ['lapsed' => $this->people->person(), 'teaches' => $this->people->person(), 'holds' => $this->people->person()];
        $registrations = array_map(fn (Person $person): Registration => $this->registrations->byAdmin($class, $person, $admin), $people);
        $this->travelTo(CarbonImmutable::instance($meeting->starts_at)->addMinutes(30));
        foreach ($registrations as $registration) {
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(CheckIns::class)->checkIn($class, $registration, $meeting, false, true, ActedBy::system()));
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(Completions::class)->set($registration, null, ActedBy::person($admin), true));
        }
        $this->assertInstanceOf(Event::class, $this->app->make(AttendanceSubmissions::class)->submit($class, ActedBy::person($admin)));
        $this->travelTo(CarbonImmutable::instance($meeting->starts_at)->addDays(5)->setTime(12, 0));
        $removing = $this->actors->actingAs(FakeActorContext::person(), fn (): Certification => DB::transaction(fn (): Certification => $this->app->make(Certifications::class)->create(
            new CertificationDetails('Certification '.$this->ids->next()->value, '', null, self::VALIDITY_DAYS, self::RENEWAL_OPENS_DAYS, self::RENEWABLE_DAYS, [RenewalMethod::Grant], $course, null, true),
        )));
        $grants = $this->app->make(CertificationRepository::class);
        foreach ($people as $person) {
            $this->assertTrue($this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => $grants->grant(null, $person, $grants->findForUpdate($removing->id) ?? $removing))));
        }
        foreach (['lapsed', 'teaches'] as $who) {
            $holding = $this->stored(CertificationHolding::class)->where('person_id', $people[$who]->id)->where('certification_id', $removing->id)->sole();
            $this->assertInstanceOf(CertificationHolding::class, $holding);
            $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(CertificationHoldings::class)->revoke($holding, ActedBy::system(), 'Left the guard off.')));
        }
        $this->assertTrue($this->actors->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(CourseInstructors::class)->add(null, $course, $people['teaches'])));
        $agreement = $this->app->make(DocumentFixture::class)->document(new PeopleSetChoice(PeopleSetKey::CompletedCourse, $courseDetails->id));
        $now = CarbonImmutable::now()->toDateTimeImmutable();
        $batch = $this->asked->ofEach(array_values($people), [$agreement]);

        foreach (['lapsed' => false, 'teaches' => true, 'holds' => true] as $who => $asked) {
            $this->assertSame($asked, $this->asked->of($people[$who], [$agreement], $now) !== [], "{$who}, one at a moment.");
            $this->assertSame($asked, $batch[$people[$who]->id][$agreement->id], "{$who}, in a batch.");
        }
    }

    public function test_a_batch_of_fifty_costs_the_statements_of_a_batch_of_five(): void
    {
        $documents = $this->app->make(DocumentFixture::class);
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Stewards '.$this->ids->next()->value, []));
        $agreements = [
            $documents->document(),
            $documents->document(new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id)),
            $documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding)),
            $documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding)),
            $documents->document(new PeopleSetChoice(PeopleSetKey::CourseRegistrants)),
        ];
        $people = [];
        for ($made = 0; $made < 50; $made++) {
            $people[] = $this->people->person();
        }

        // A first read loads what a process reads once; it is not counted.
        $this->asked->ofEach([$people[0]], $agreements);
        $few = $this->statementsOf(fn (): array => $this->asked->ofEach(array_slice($people, 0, 5), $agreements));
        $many = $this->statementsOf(fn (): array => $this->asked->ofEach($people, $agreements));

        $this->assertSame($few, $many, 'The same statements for fifty as for five.');
        $this->assertSame(0, $this->statementsOf(fn (): array => $this->asked->ofEach($people, [$agreements[0]])), 'An agreement for everyone reads nothing.');
    }

    public function test_the_agreements_in_use_asked_of_one_person_cost_the_same_however_many_records_their_sets_name_and_no_more_than_the_include_states(): void
    {
        $person = $this->member(null);
        $this->agreementsForEverySet();
        $this->app->make(AskedAgreements::class)->inUseAskedOf($person, CarbonImmutable::now()->toDateTimeImmutable());
        $few = $this->statementsOf(fn (): array => $this->asked->inUseAskedOf($person, CarbonImmutable::now()->toDateTimeImmutable()));
        $this->agreementsForEverySet();
        $this->agreementsForEverySet();
        $many = $this->statementsOf(fn (): array => $this->asked->inUseAskedOf($person, CarbonImmutable::now()->toDateTimeImmutable()));

        $this->assertSame($few, $many, 'Three records of each set cost what one does.');
        $include = $this->app->make(PersonAgreementsInclude::class);
        $this->assertLessThanOrEqual($include->statements(), $this->statementsOf(fn (): object => $include->page($person, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true))), 'The include runs no more than it states, an agreement for every set in use.');
    }

    public function test_a_narrowed_audience_stops_asking_at_once_and_a_widened_one_asks_at_once(): void
    {
        $agreement = $this->app->make(DocumentFixture::class)->document();
        $nonmember = $this->people->person();
        $member = $this->member(null);
        $now = CarbonImmutable::now()->toDateTimeImmutable();
        $this->assertSame([$agreement], $this->asked->of($nonmember, [$agreement], $now));

        $this->setAudience($agreement, new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $this->assertSame([], $this->asked->of($nonmember, [$agreement], $now), 'Narrowed: no longer asked of a nonmember.');
        $this->assertSame([$agreement], $this->asked->of($member, [$agreement], $now), 'Still asked of a member.');
        $this->assertSame([$nonmember->id => [$agreement->id => false], $member->id => [$agreement->id => true]], $this->asked->ofEach([$nonmember, $member], [$agreement]));

        $this->setAudience($agreement, null);
        $this->assertSame([$agreement], $this->asked->of($nonmember, [$agreement], $now), 'Widened: asked again.');
    }

    /**
     * An agreement for each set a document may be for, each chosen with a record of its own where the set names
     * one.
     */
    private function agreementsForEverySet(): void
    {
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Stewards '.$this->ids->next()->value, []));
        $course = $this->ground->twoPriceCourse($this->money(3000), $this->money(4500), $this->money(800));
        $event = $this->events->twoPriceClass($this->ground->area(), $this->category, $course, $this->at(10));
        $audiences = [
            new PeopleSetChoice(PeopleSetKey::GoodStanding),
            new PeopleSetChoice(PeopleSetKey::GoodStandingOrGrace),
            new PeopleSetChoice(PeopleSetKey::OnPlan, $this->fixture->plan()->public_id),
            new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id),
            new PeopleSetChoice(PeopleSetKey::CertificationHolders, $this->certification()->public_id),
            new PeopleSetChoice(PeopleSetKey::EventRegistrants, $event->public_id),
            new PeopleSetChoice(PeopleSetKey::Instructors),
            new PeopleSetChoice(PeopleSetKey::CourseRegistrants),
            new PeopleSetChoice(PeopleSetKey::CompletedCourse, $course->id),
        ];
        $book = $this->app->make(DocumentRepository::class);
        foreach ($audiences as $audience) {
            $agreement = $this->app->make(DocumentFixture::class)->agreement();
            $this->assertInstanceOf(Document::class, $book->change($agreement, new DocumentChange(true, $audience), null));
        }
    }

    /**
     * The names of some agreements, in their order.
     *
     * @param  array<string, Document>  $named  The agreements, by name.
     * @param  list<Document>  $agreements  Some of them.
     * @return list<string>
     */
    private function names(array $named, array $agreements): array
    {
        $byKey = [];
        foreach ($named as $name => $agreement) {
            $byKey[$agreement->id] = $name;
        }

        return array_map(static fn (Document $agreement): string => $byKey[$agreement->id], $agreements);
    }

    /**
     * Set who a document is for, through the documents' own change.
     *
     * @param  Document  $document  The document.
     * @param  ?PeopleSetChoice  $audience  The set; null for everyone.
     */
    private function setAudience(Document $document, ?PeopleSetChoice $audience): void
    {
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentRepository::class)->change($document, new DocumentChange(true, $audience), null));
    }

    /**
     * A person granted a certification some days ago.
     *
     * @param  Certification  $certification  The certification.
     * @param  int  $daysAgo  How many days before now it was granted.
     */
    private function holderSince(Certification $certification, int $daysAgo): Person
    {
        $person = $this->people->person();
        $now = CarbonImmutable::now();
        $this->travelTo($now->subDays($daysAgo));
        $grants = $this->app->make(CertificationRepository::class);
        $this->assertTrue(DB::transaction(static fn (): mixed => $grants->grant(null, $person, $grants->findForUpdate($certification->id) ?? $certification)));
        $this->travelTo($now);

        return $person;
    }

    /**
     * A certification with a validity period and a time to renew after it.
     */
    private function certification(): Certification
    {
        return DB::transaction(fn (): Certification => $this->app->make(Certifications::class)->create(new CertificationDetails('Certification '.$this->ids->next()->value, '', null, self::VALIDITY_DAYS, self::RENEWAL_OPENS_DAYS, self::RENEWABLE_DAYS, [RenewalMethod::Grant], null, null)));
    }

    /**
     * How many statements some work sends to the database.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
