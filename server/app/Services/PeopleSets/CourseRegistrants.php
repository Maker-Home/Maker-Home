<?php

declare(strict_types=1);

namespace App\Services\PeopleSets;

use App\Contracts\People\GuardianshipRepository;
use App\Contracts\PeopleSets\PeopleSetOfDocument;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Courses\CourseDocument;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Services\Events\EventInstructors;
use App\Services\Registrations\RegistrationReader;
use Psr\Clock\ClockInterface;

/**
 * The people registered for a class of a course a document goes with (docs/design.md CNT-1, CNT-7, EVT-11,
 * AGE-8): a person whose registration for a class of one of the document's courses is confirmed and not
 * canceled, as the registrations part says who is registered, before, during and after the class and whether or
 * not they came; each person named to teach such a class, as the events part names them; and each guardian of
 * today of such a registrant under 18, as the set of an event's registrants reaches them. A registration canceled,
 * or one whose purchase is not completed, holds nobody, and so does a class canceled; a class not canceled
 * counts, a draft as well as one published, for its registrants and its instructors alike. A page of documents
 * is asked at once ({@see listDocumentsContaining()}), in a fixed number of statements. The document's courses are read
 * when asked, so a course that stops carrying it stops giving it, and a document that goes
 * with no course holds nobody. It names no record, and is read with its document alone: with none, it holds
 * nobody. Nothing is stored.
 */
final readonly class CourseRegistrants implements PeopleSetOfDocument
{
    /**
     * @param  RegistrationReader  $registrations  Who is registered for a class of some courses at a moment.
     * @param  EventInstructors  $instructors  Who is named to teach a class of some courses.
     * @param  GuardianshipRepository  $guardianships  The guardians of today of a person under 18.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private RegistrationReader $registrations,
        private EventInstructors $instructors,
        private GuardianshipRepository $guardianships,
        private ClockInterface $clock,
    ) {}

    /**
     * The set of the people registered for a class of a document's course.
     */
    #[\Override]
    public function key(): PeopleSetKey
    {
        return PeopleSetKey::CourseRegistrants;
    }

    /**
     * With no document, nobody is in it.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $recordId  None: the set names no record.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function contains(Person $person, ?string $recordId, \DateTimeImmutable $at): bool
    {
        return false;
    }

    /**
     * It is chosen with no record, as a document's audience.
     *
     * @param  ?string  $recordId  The record sent; null where none was.
     */
    #[\Override]
    public function isChoosable(?string $recordId): bool
    {
        return $recordId === null;
    }

    /**
     * With no document, nobody is in it.
     *
     * @param  ?string  $recordId  None: the set names no record.
     * @return list<Person>
     */
    #[\Override]
    public function listPeople(?string $recordId): array
    {
        return [];
    }

    /**
     * It names no record.
     *
     * @param  list<string>  $recordIds  The ids asked.
     * @return array<string, string>
     */
    #[\Override]
    public function getRecordNames(array $recordIds): array
    {
        return [];
    }

    /**
     * Whether the person was registered for a class of one of the document's courses at the moment, is named to
     * teach one, or is a guardian of today of a person under 18 who was registered: {@see listDocumentsContaining()} asked
     * of the one document, so the read of one and the read of a page never differ.
     *
     * @param  Person  $person  The person.
     * @param  Document  $document  The document.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function containsForDocument(Person $person, Document $document, \DateTimeImmutable $at): bool
    {
        return $this->listDocumentsContaining($person, [$document], $at) !== [];
    }

    /**
     * Which of some documents the person reads: those that go with a course the person reaches. The documents'
     * courses are read in one statement, and the person's courses in a fixed few, and nothing more is read where
     * no document goes with a course.
     *
     * @param  Person  $person  The person.
     * @param  list<Document>  $documents  The documents, each for the set.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<int>
     */
    #[\Override]
    public function listDocumentsContaining(Person $person, array $documents, \DateTimeImmutable $at): array
    {
        $courses = $this->getRecordsByDocument($documents);
        if ($courses === []) {
            return [];
        }
        $reached = array_flip($this->listRecordsContainingPerson($person, $at));
        $read = [];
        foreach ($courses as $documentKey => $ofDocument) {
            foreach ($ofDocument as $courseId) {
                if (isset($reached[$courseId])) {
                    $read[] = $documentKey;
                    break;
                }
            }
        }

        return $read;
    }

    /**
     * The courses each document goes with, read from the courses' lists now, so a course that stops carrying a
     * document stops giving it.
     *
     * @param  list<Document>  $documents  The documents.
     * @return array<int, list<string>> The courses' public ids, by the document's row key.
     */
    #[\Override]
    public function getRecordsByDocument(array $documents): array
    {
        if ($documents === []) {
            return [];
        }
        $rows = CourseDocument::query()->join('courses', 'courses.id', '=', 'course_documents.course_id')
            ->whereIn('course_documents.document_id', array_map(static fn (Document $document): int => $document->id, $documents))
            ->get(['course_documents.document_id', 'courses.public_id']);
        $courses = [];
        foreach ($rows as $row) {
            $courses[(int) $row->getAttribute('document_id')][] = (string) $row->getAttribute('public_id');
        }

        return $courses;
    }

    /**
     * The courses a person reaches at a moment: those they were registered for a class of then, those they are
     * named to teach a class of, and those a child of theirs under 18 today was registered for a class of then.
     * Read in a fixed number of statements.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<string> The courses' public ids, each once.
     */
    #[\Override]
    public function listRecordsContainingPerson(Person $person, \DateTimeImmutable $at): array
    {
        $registrants = [$person->id, ...array_map(static fn (Person $child): int => $child->id, $this->guardianships->getChildren($person))];

        return array_values(array_unique([...$this->registrations->coursesRegisteredForAt($registrants, $at), ...$this->instructors->coursesNamedOnAt($person->id, $at)]));
    }

    /**
     * Everyone registered for a class of one of the document's courses now, then those named to teach one, then
     * the guardians of the registrants under 18, each once, in a fixed number of statements, by the same rules
     * {@see listRecordsContainingPerson()} reads a person by.
     *
     * @param  Document  $document  The document.
     * @return list<Person>
     */
    #[\Override]
    public function listPeopleForDocument(Document $document): array
    {
        $courses = array_values(array_map(intval(...), CourseDocument::query()->where('document_id', $document->id)->pluck('course_id')->all()));
        if ($courses === []) {
            return [];
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $registered = $this->registrations->registeredForCoursesAt($courses, $now);
        $keys = array_values(array_unique([...$registered, ...$this->instructors->namedOnClassesOf($courses, $now)]));
        if ($keys === []) {
            return [];
        }
        $people = [];
        foreach (Person::query()->whereKey($keys)->whereNull('merged_into_person_id')->orderBy('id')->get() as $person) {
            $people[$person->id] = $person;
        }
        $registrants = array_values(array_filter($people, static fn (Person $person): bool => in_array($person->id, $registered, true)));
        foreach ($this->guardianships->getGuardiansByPerson($registrants) as $guardians) {
            foreach ($guardians as $guardian) {
                $people[$guardian->id] ??= $guardian;
            }
        }

        return array_values($people);
    }
}
