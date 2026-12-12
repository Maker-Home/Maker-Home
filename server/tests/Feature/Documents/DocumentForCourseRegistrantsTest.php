<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Contracts\People\GuardianshipRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Events\EventAudience;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Courses\Course;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentFile;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Courses\Courses;
use App\Services\Documents\AttachedDocuments;
use App\Services\Documents\DocumentSearchSource;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventRepository;
use App\Services\Registrations\CheckIns;
use App\Support\ActedBy;
use App\Support\Events\CourseDetails;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Refusal;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchResult;
use Carbon\CarbonImmutable;
use Database\Fixtures\DocumentFixture;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Registrations\RegistrationsTestCase;
use Tests\Support\Files\LocalStorageInTest;

/**
 * A document for the people registered for a class of its course (docs/design.md CNT-1, CNT-7, EVT-11, AGE-8):
 * for a document that goes with two courses, read by a person whose registration for a class of either is
 * confirmed, before the class, on its day and after it, whether or not they came, a draft class's among them, by
 * the instructors of each course's classes and by the guardian of a registrant under 18 until the registrant is 18
 * or the tie is removed; and by nobody whose registration was canceled or whose purchase is not completed, nobody
 * of a canceled class, nobody of a course that stops carrying it, nobody not signed in, nor an instructor or a
 * registrant of another course. Each is asked through the read, the read of a file, the list and search, the clock
 * stopped, and the question for one person agrees with the listing of the set's people. A personal token reads as
 * its person does, within what its maker narrowed it to. A document for the set that goes with no course is read by
 * nobody but a caller who reads every document.
 */
final class DocumentForCourseRegistrantsTest extends RegistrationsTestCase
{
    use LocalStorageInTest;

    /** The set of the people registered for a class of a document's course. */
    private PeopleSetChoice $set;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->useLocalStorageRoot();
        $this->placeLocalStorage();
        $this->set = new PeopleSetChoice(PeopleSetKey::CourseRegistrants);
    }

    public function test_the_people_registered_for_a_class_of_either_course_its_instructors_and_a_minor_s_guardian_read_it_and_nobody_else_does(): void
    {
        $area = $this->ground->area();
        $first = $this->ground->membersCourse($this->money(2500));
        $second = $this->ground->twoPriceCourse($this->money(3000), $this->money(4500), $this->money(800));
        $other = $this->ground->membersCourse($this->money(2500));
        $firstClass = $this->events->membersClass($area, $this->category, $first, $this->at(10));
        $secondClass = $this->events->twoPriceClass($area, $this->category, $second, $this->at(12));
        $otherClass = $this->events->membersClass($area, $this->category, $other, $this->at(14));
        $canceledTeacher = $this->people->withSignIn();
        $canceledClass = $this->classOf($first, $canceledTeacher, 16);
        $draftTeacher = $this->people->withSignIn();
        $draftClass = $this->classOf($first, $draftTeacher, 18);
        $document = $this->app->make(DocumentFixture::class)->document($this->set, 'The handout.');
        [$file] = $this->app->make(DocumentFixture::class)->file($document);
        $this->carriedBy($first, [$document]);
        $this->carriedBy($second, [$document]);

        $admin = $this->people->withSignIn();
        $came = $this->member(null);
        $cameSeat = $this->registrations->byAdmin($firstClass, $came, $admin);
        $notCame = $this->member(null);
        $this->registrations->byAdmin($secondClass, $notCame, $admin);
        $canceled = $this->member(null);
        $this->registrations->canceled($this->registrations->byAdmin($firstClass, $canceled, $admin), $canceled);
        $unpaid = $this->member(null);
        $unpaidSeat = $this->registrations->byAdmin($firstClass, $unpaid, $admin, false);
        $this->assertNull($this->stored(Registration::class)->whereKey($unpaidSeat->id)->value('confirmed_at'), 'Its purchase is not completed.');
        $elsewhere = $this->member(null);
        $this->registrations->byAdmin($otherClass, $elsewhere, $admin);
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(17);
        $this->signAgreement($minor, $guardian);
        $this->registrations->byAdmin($secondClass, $minor, $admin);
        ['guardian' => $formerGuardian, 'minor' => $younger] = $this->people->guardianAndMinor(15);
        $this->signAgreement($younger, $formerGuardian);
        $this->registrations->byAdmin($secondClass, $younger, $admin);
        $ofCanceledClass = $this->member(null);
        $this->registrations->byAdmin($canceledClass, $ofCanceledClass, $admin);
        $this->assertInstanceOf(Event::class, $this->app->make(EventRepository::class)->cancel($canceledClass, 'The room is closed.'));
        $ofDraft = $this->member(null);
        $this->registrations->byAdmin($draftClass, $ofDraft, $admin);
        // The import brings a draft class with its registrations: a published class taken back to a draft stands in.
        DB::transaction(static function () use ($draftClass): void {
            $draftClass->published_at = null;
            $draftClass->save();
        });
        $teaches = $this->app->make(EventInstructors::class)->of([$firstClass, $secondClass, $otherClass]);
        $reads = [
            'came' => [$came, true],
            'did not come' => [$notCame, true],
            'the minor' => [$minor, true],
            'the minor\'s guardian' => [$guardian, true],
            'an instructor of the class' => [$teaches[$firstClass->id][0], true],
            'an instructor of the second course\'s class' => [$teaches[$secondClass->id][0], true],
            'registered for a draft class' => [$ofDraft, true],
            'an instructor of a draft class' => [$draftTeacher, true],
            'canceled' => [$canceled, false],
            'purchase not completed' => [$unpaid, false],
            'registered for a canceled class' => [$ofCanceledClass, false],
            'an instructor of a canceled class' => [$canceledTeacher, false],
            'an instructor of another course' => [$teaches[$otherClass->id][0], false],
            'registered for another course' => [$elsewhere, false],
        ];
        $courses = [$first->id, $second->id];

        $this->assertReadingsAgree($document, $reads);
        $this->assertSame([], $this->app->make(PeopleSets::class)->people($this->set), 'With no document, nobody.');
        $this->assertNobodySignedInIsRefused($document, $file);

        $this->assertReads($document, $file, $courses, $reads, 'Before the class');
        $this->travelTo(CarbonImmutable::instance($this->firstMeeting($firstClass)->starts_at)->addMinutes(30));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(CheckIns::class)->checkIn($firstClass, $cameSeat, $this->firstMeeting($firstClass), false, true, ActedBy::system()));
        $this->assertReads($document, $file, $courses, $reads, 'On its day');
        $this->travelTo($this->today->addDays(40)->setTime(12, 0));
        $this->assertReads($document, $file, $courses, $reads, 'After it');
        $this->assertReadingsAgree($document, $reads);
        $this->assertTokensReadAsTheirPerson($document, $came);

        $this->assertReads($document, $file, $courses, ['a guardian before the tie is removed' => [$formerGuardian, true]], 'With the tie');
        $this->assertTrue($this->app->make(GuardianshipRepository::class)->remove($formerGuardian, $younger));
        $this->assertReads($document, $file, $courses, ['a guardian whose tie was removed' => [$formerGuardian, false], 'their child' => [$younger, true]], 'Once the tie is removed');

        $this->travelTo($this->today->addDays(370)->setTime(12, 0));
        $this->assertReads($document, $file, $courses, ['the registrant, now 18' => [$minor, true], 'their guardian' => [$guardian, false]], 'Once the registrant is 18');

        $this->carriedBy($second, []);
        $this->assertReads($document, $file, $courses, ['registered for the course that stopped carrying it' => [$notCame, false], 'registered for the course that still does' => [$came, true]], 'Once a course stops carrying it');
    }

    public function test_a_document_for_the_set_that_goes_with_no_course_is_read_only_by_a_caller_who_reads_every_document(): void
    {
        $class = $this->membersClass();
        $document = $this->app->make(DocumentFixture::class)->document($this->set, 'No course carries it.');
        $registered = $this->member(null);
        $this->registrations->byAdmin($class, $registered, $this->people->withSignIn());
        [, $asRegistered] = $this->signedIn(person: $registered);
        [, $asReader] = $this->signedIn([Permission::MessagesDocumentView]);

        $refused = $this->callOperation('GET', '/api/v1/documents/'.$document->public_id, headers: $asRegistered)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->assertSame('This is for the people registered for a class of its course.', $refused->json('error.message'));
        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id, headers: $asReader)->assertStatus(200)->assertJsonPath('body', 'No course carries it.');
    }

    /**
     * Assert that the question for one person and the listing of the set's people agree for a document: every
     * person the listing gives is answered yes, and every other no.
     *
     * @param  Document  $document  The document.
     * @param  array<string, array{0: Person, 1: bool}>  $reads  Each person, and whether they read it.
     */
    private function assertReadingsAgree(Document $document, array $reads): void
    {
        $sets = $this->app->make(PeopleSets::class);
        $listed = array_map(static fn (Person $person): int => $person->id, $sets->peopleForDocument($this->set, $document));
        $now = CarbonImmutable::now()->toDateTimeImmutable();
        foreach ($reads as $case => [$person, $reader]) {
            $this->assertSame($reader, in_array($person->id, $listed, true), "{$case}: the listing.");
            $this->assertSame($reader, $sets->containsForDocument($this->set, $person, $document, $now), "{$case}: the question.");
        }
        foreach ($sets->peopleForDocument($this->set, $document) as $person) {
            $this->assertTrue($sets->containsForDocument($this->set, $person, $document, $now), 'Each person listed is answered yes.');
        }
    }

    /**
     * Assert that a caller with no sign-in is refused the document and its file as anyone outside the set is,
     * and is not given it in the list.
     *
     * @param  Document  $document  The document.
     * @param  DocumentFile  $file  Its file.
     */
    private function assertNobodySignedInIsRefused(Document $document, DocumentFile $file): void
    {
        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id.'/files/'.$file->public_id)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $listed = $this->callOperation('GET', '/api/v1/documents?courseId='.$this->coursesOf($document)[0])->assertStatus(200);
        $this->assertNotContains($document->public_id, array_column((array) $listed->json('items'), 'id'), 'Nobody signed in: the list.');
    }

    /**
     * Assert that a personal token of a person in the set reads the document as its person does, whole or narrowed
     * by its maker to reading messages, and that one narrowed to another area is refused for its scope.
     *
     * @param  Document  $document  The document.
     * @param  Person  $person  A person who reads it.
     */
    private function assertTokensReadAsTheirPerson(Document $document, Person $person): void
    {
        $path = '/api/v1/documents/'.$document->public_id;
        $whole = $this->callers->withPersonalToken($person)['headers'];
        $this->callOperation('GET', $path, headers: $whole)->assertStatus(200)->assertJsonPath('body', 'The handout.');
        $listed = $this->callOperation('GET', '/api/v1/documents?courseId='.$this->coursesOf($document)[0], headers: $whole)->assertStatus(200);
        $this->assertContains($document->public_id, array_column((array) $listed->json('items'), 'id'), 'A whole token: the list.');
        $reading = $this->callers->withPersonalToken($person, [TokenScope::MessagesRead])['headers'];
        $this->callOperation('GET', $path, headers: $reading)->assertStatus(200)->assertJsonPath('body', 'The handout.');
        $elsewhere = $this->callers->withPersonalToken($person, [TokenScope::EventsRead])['headers'];
        $this->callOperation('GET', $path, headers: $elsewhere)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }

    /**
     * Assert who reads a document, each signed in afresh at the moment: through its read, the read of its file,
     * the list of the documents of its first course, and search.
     *
     * @param  Document  $document  The document.
     * @param  DocumentFile  $file  Its file.
     * @param  list<string>  $courses  The public ids of the courses it went with when the test began.
     * @param  array<string, array{0: Person, 1: bool}>  $reads  Each caller, and whether they read it.
     * @param  string  $moment  When, for the messages.
     */
    private function assertReads(Document $document, DocumentFile $file, array $courses, array $reads, string $moment): void
    {
        $search = $this->app->make(DocumentSearchSource::class);
        $keys = array_map(static fn (string $course): string => 'courseRegistrants//'.$course, $courses);
        foreach ($reads as $case => [$person, $reader]) {
            [, $headers] = $this->signedIn(person: $person);
            $read = $this->callOperation('GET', '/api/v1/documents/'.$document->public_id, headers: $headers);
            $readFile = $this->callOperation('GET', '/api/v1/documents/'.$document->public_id.'/files/'.$file->public_id, headers: $headers);
            $this->assertSame($reader ? 200 : 403, $read->status(), "{$moment}, {$case}: the read.");
            if ($reader) {
                $read->assertJsonPath('body', 'The handout.');
                $readFile->assertStatus(200);
            } else {
                $read->assertJsonPath('error.code', 'audienceExcludes')->assertJsonPath('error.audience.set', 'courseRegistrants');
                $readFile->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
            }
            $listed = $this->callOperation('GET', '/api/v1/documents?courseId='.$courses[0], headers: $headers)->assertStatus(200);
            $this->assertSame($reader, in_array($document->public_id, array_column((array) $listed->json('items'), 'id'), true), "{$moment}, {$case}: the list.");
            $caller = $this->callers->caller($person);
            $ask = $search->getQuery($caller, 'handout', 10, 0);
            $this->assertNotNull($ask);
            $audiences = [];
            foreach ($ask->conditions as $condition) {
                $audiences = $condition->field === 'audience' ? array_map(strval(...), (array) $condition->value) : $audiences;
            }
            if ($reader) {
                $this->assertNotSame([], array_intersect($keys, $audiences), "{$moment}, {$case}: the search asks a course of it.");
            }
            $this->assertSame($reader ? [$document->public_id] : [], array_map(static fn (SearchResult $line): string => $line->id, $search->listLines($caller, [new SearchHit($document->public_id)])), "{$moment}, {$case}: the search's lines.");
        }
    }

    /**
     * A published class of a course for members, taught by a person given.
     *
     * @param  CourseDetails  $course  The course.
     * @param  Person  $teacher  Who teaches it.
     * @param  int  $days  How many days from now it starts.
     */
    private function classOf(CourseDetails $course, Person $teacher, int $days): Event
    {
        return $this->events->event('Safety class one', [$this->category], EventFixture::area($this->ground->area()), $this->at($days), ['courseId' => $course->id, 'audience' => EventAudience::Members], instructors: [$teacher]);
    }

    /**
     * The public ids of the courses that carry a document now.
     *
     * @param  Document  $document  The document.
     * @return list<string>
     */
    private function coursesOf(Document $document): array
    {
        return array_values(array_map(strval(...), DB::table('course_documents')->join('courses', 'courses.id', '=', 'course_documents.course_id')->where('course_documents.document_id', $document->id)->orderBy('courses.id')->pluck('courses.public_id')->all()));
    }

    /**
     * Set a course's documents whole, past the operations.
     *
     * @param  CourseDetails  $details  The course.
     * @param  list<Document>  $documents  Its documents.
     */
    private function carriedBy(CourseDetails $details, array $documents): void
    {
        $course = $this->app->make(Courses::class)->record($details->id);
        $this->assertInstanceOf(Course::class, $course);
        $this->assertNull(DB::transaction(fn (): mixed => $this->app->make(AttachedDocuments::class)->setOnCourse($course, $documents)));
    }

    /**
     * A class's one meeting.
     *
     * @param  Event  $class  The class.
     */
    private function firstMeeting(Event $class): EventMeeting
    {
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $class->id)->orderBy('starts_at')->first();
        $this->assertInstanceOf(EventMeeting::class, $meeting);

        return $meeting;
    }
}
