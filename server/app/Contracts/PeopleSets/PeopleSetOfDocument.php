<?php

declare(strict_types=1);

namespace App\Contracts\PeopleSets;

use App\Models\Documents\Document;
use App\Models\People\Person;

/**
 * A set of people read with the document it is the audience of (docs/design.md CNT-1, CNT-7): the people
 * registered for a session of a program the document goes with follow the document's programs, so who is in it is
 * worked out from the document and what is recorded at the moment asked, and nothing keeps the answer. Its plain
 * reading ({@see PeopleSet}), with no document, holds nobody.
 */
interface PeopleSetOfDocument extends PeopleSet
{
    /**
     * Whether a person is in the set of a document at a moment.
     *
     * @param  Person  $person  The person.
     * @param  Document  $document  The document whose audience the set is.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    public function containsForDocument(Person $person, Document $document, \DateTimeImmutable $at): bool;

    /**
     * Which of some documents a person is in the set of at a moment, as {@see containsForDocument()} answers it
     * for one, in a fixed number of statements however many documents are asked: the records each document's
     * set follows ({@see getRecordsByDocument()}) set against those the person reaches ({@see listRecordsContainingPerson()}).
     *
     * @param  Person  $person  The person.
     * @param  list<Document>  $documents  The documents, each for the set.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<int> The row keys of those whose set holds the person.
     */
    public function listDocumentsContaining(Person $person, array $documents, \DateTimeImmutable $at): array;

    /**
     * The records each of some documents' set follows, by their public ids, in one statement: a person who
     * reaches one of a document's records is in its set.
     *
     * @param  list<Document>  $documents  The documents.
     * @return array<int, list<string>> By the document's row key; a document that follows none is left out.
     */
    public function getRecordsByDocument(array $documents): array;

    /**
     * The records a person reaches at a moment, by their public ids, in a fixed number of statements: they are
     * in the set of each document that follows one of them.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<string>
     */
    public function listRecordsContainingPerson(Person $person, \DateTimeImmutable $at): array;

    /**
     * Everyone in the set of a document now, in the order they were first recorded. A person merged into
     * another is never listed.
     *
     * @param  Document  $document  The document whose audience the set is.
     * @return list<Person>
     */
    public function listPeopleForDocument(Document $document): array;
}
