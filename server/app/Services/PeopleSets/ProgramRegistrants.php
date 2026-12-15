<?php

declare(strict_types=1);

namespace App\Services\PeopleSets;

use App\Contracts\People\GuardianshipRepository;
use App\Contracts\PeopleSets\PeopleSetOfDocument;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Models\Programs\ProgramDocument;
use App\Services\Registrations\RegistrationReader;
use App\Services\Sessions\SessionInstructors;
use Psr\Clock\ClockInterface;

/**
 * The people registered for a session of a program a document goes with (docs/design.md CNT-1, CNT-7, EVT-11,
 * AGE-8): a person whose registration for a class of one of the document's programs is confirmed and not
 * canceled, as the registrations part says who is registered, before, during and after the class and whether or
 * not they came; each person named to teach such a class, as the events part names them; and each guardian of
 * today of such a registrant under 18, as the set of a session's registrants reaches them. A registration canceled,
 * or one whose purchase is not completed, holds nobody, and so does a class canceled; a class not canceled
 * counts, a draft as well as one published, for its registrants and its instructors alike. A page of documents
 * is asked at once ({@see listDocumentsContaining()}), in a fixed number of statements. The document's programs are read
 * when asked, so a program that stops carrying it stops giving it, and a document that goes
 * with no program holds nobody. It names no record, and is read with its document alone: with none, it holds
 * nobody. Nothing is stored.
 */
final readonly class ProgramRegistrants implements PeopleSetOfDocument
{
    /**
     * @param  RegistrationReader  $registrations  Who is registered for a class of some programs at a moment.
     * @param  SessionInstructors  $instructors  Who is named to teach a class of some programs.
     * @param  GuardianshipRepository  $guardianships  The guardians of today of a person under 18.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private RegistrationReader $registrations,
        private SessionInstructors $instructors,
        private GuardianshipRepository $guardianships,
        private ClockInterface $clock,
    ) {}

    /**
     * The set of the people registered for a class of a document's program.
     */
    #[\Override]
    public function key(): PeopleSetKey
    {
        return PeopleSetKey::ProgramRegistrants;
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
     * Whether the person was registered for a class of one of the document's programs at the moment, is named to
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
     * Which of some documents the person reads: those that go with a program the person reaches. The documents'
     * programs are read in one statement, and the person's programs in a fixed few, and nothing more is read where
     * no document goes with a program.
     *
     * @param  Person  $person  The person.
     * @param  list<Document>  $documents  The documents, each for the set.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<int>
     */
    #[\Override]
    public function listDocumentsContaining(Person $person, array $documents, \DateTimeImmutable $at): array
    {
        $programs = $this->getRecordsByDocument($documents);
        if ($programs === []) {
            return [];
        }
        $reached = array_flip($this->listRecordsContainingPerson($person, $at));
        $read = [];
        foreach ($programs as $documentKey => $ofDocument) {
            foreach ($ofDocument as $programId) {
                if (isset($reached[$programId])) {
                    $read[] = $documentKey;
                    break;
                }
            }
        }

        return $read;
    }

    /**
     * The programs each document goes with, read from the programs' lists now, so a program that stops carrying a
     * document stops giving it.
     *
     * @param  list<Document>  $documents  The documents.
     * @return array<int, list<string>> The programs' public ids, by the document's row key.
     */
    #[\Override]
    public function getRecordsByDocument(array $documents): array
    {
        if ($documents === []) {
            return [];
        }
        $rows = ProgramDocument::query()->join('programs', 'programs.id', '=', 'program_documents.program_id')
            ->whereIn('program_documents.document_id', array_map(static fn (Document $document): int => $document->id, $documents))
            ->get(['program_documents.document_id', 'programs.public_id']);
        $programs = [];
        foreach ($rows as $row) {
            $programs[(int) $row->getAttribute('document_id')][] = (string) $row->getAttribute('public_id');
        }

        return $programs;
    }

    /**
     * The programs a person reaches at a moment: those they were registered for a class of then, those they are
     * named to teach a class of, and those a child of theirs under 18 today was registered for a class of then.
     * Read in a fixed number of statements.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<string> The programs' public ids, each once.
     */
    #[\Override]
    public function listRecordsContainingPerson(Person $person, \DateTimeImmutable $at): array
    {
        $registrants = [$person->id, ...array_map(static fn (Person $child): int => $child->id, $this->guardianships->getChildren($person))];

        return array_values(array_unique([...$this->registrations->programsRegisteredForAt($registrants, $at), ...$this->instructors->programsNamedOnAt($person->id, $at)]));
    }

    /**
     * Everyone registered for a class of one of the document's programs now, then those named to teach one, then
     * the guardians of the registrants under 18, each once, in a fixed number of statements, by the same rules
     * {@see listRecordsContainingPerson()} reads a person by.
     *
     * @param  Document  $document  The document.
     * @return list<Person>
     */
    #[\Override]
    public function listPeopleForDocument(Document $document): array
    {
        $programs = array_values(array_map(intval(...), ProgramDocument::query()->where('document_id', $document->id)->pluck('program_id')->all()));
        if ($programs === []) {
            return [];
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $registered = $this->registrations->registeredForProgramsAt($programs, $now);
        $keys = array_values(array_unique([...$registered, ...$this->instructors->namedOnClassesOf($programs, $now)]));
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
