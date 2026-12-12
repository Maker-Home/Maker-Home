<?php

declare(strict_types=1);

namespace App\Support\PeopleSets;

use App\Contracts\PeopleSets\PeopleSet;
use App\Contracts\PeopleSets\PeopleSetGrowth;
use App\Contracts\PeopleSets\PeopleSetOfDocument;
use App\Contracts\PeopleSets\PeopleSetOfRecords;
use App\Contracts\PeopleSets\PeopleSetOfStatus;
use App\Contracts\PeopleSets\PeopleSetWhileRenewable;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Documents\Document;
use App\Models\People\Person;
use Closure;

/**
 * The one registry of sets of people (docs/design.md MSG-3, CNT-1, SLK-4): each set registered once, by
 * its key, from the service provider of the part that answers it. A computed mailing list, a page's
 * audience and a directory sync each name a set and ask here; nothing else decides who is in one. A
 * set nobody registered holds nobody.
 */
final class PeopleSets
{
    /** @var array<string, Closure(): PeopleSet> */
    private array $makers = [];

    /** @var array<string, PeopleSet> */
    private array $made = [];

    /**
     * Register a set, made the first time it is asked.
     *
     * @param  PeopleSetKey  $key  The set.
     * @param  Closure(): PeopleSet  $maker  Makes it.
     *
     * @throws \LogicException When the set is registered already: one part answers each.
     */
    public function add(PeopleSetKey $key, Closure $maker): void
    {
        if (isset($this->makers[$key->value])) {
            throw new \LogicException("The set of people {$key->value} is registered already.");
        }
        $this->makers[$key->value] = $maker;
    }

    /**
     * The sets registered.
     *
     * @return list<PeopleSetKey>
     */
    public function keys(): array
    {
        return array_values(array_filter(PeopleSetKey::cases(), fn (PeopleSetKey $key): bool => isset($this->makers[$key->value])));
    }

    /**
     * Whether a person is in a set at a moment: never in a set nobody registered.
     *
     * @param  PeopleSetChoice  $choice  The set.
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    public function contains(PeopleSetChoice $choice, Person $person, \DateTimeImmutable $at): bool
    {
        return $this->set($choice->key)?->contains($person, $choice->recordId, $at) ?? false;
    }

    /**
     * Whether a person is in a set at a moment, read while what it follows can still be renewed, as a
     * document for the set is read (CNT-7): the set's longer reading where it has one
     * ({@see PeopleSetWhileRenewable}), and {@see contains()} where it has none.
     *
     * @param  PeopleSetChoice  $choice  The set.
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    public function containsWhileRenewable(PeopleSetChoice $choice, Person $person, \DateTimeImmutable $at): bool
    {
        $set = $this->set($choice->key);

        return $set instanceof PeopleSetWhileRenewable ? $set->containsWhileRenewable($person, $choice->recordId, $at) : $this->contains($choice, $person, $at);
    }

    /**
     * Whether a person is in a set at a moment as the audience of one document (CNT-1, CNT-7): a set read with
     * its document ({@see PeopleSetOfDocument}) asks that document, and any other is read as a document's set is
     * ({@see containsWhileRenewable()}).
     *
     * @param  PeopleSetChoice  $choice  The set.
     * @param  Person  $person  The person.
     * @param  Document  $document  The document whose audience it is.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    public function containsForDocument(PeopleSetChoice $choice, Person $person, Document $document, \DateTimeImmutable $at): bool
    {
        $set = $this->set($choice->key);

        return $set instanceof PeopleSetOfDocument ? $set->containsForDocument($person, $document, $at) : $this->containsWhileRenewable($choice, $person, $at);
    }

    /**
     * Everyone in a set now as the audience of one document, as {@see containsForDocument()} reads it.
     *
     * @param  PeopleSetChoice  $choice  The set.
     * @param  Document  $document  The document whose audience it is.
     * @return list<Person>
     */
    public function peopleForDocument(PeopleSetChoice $choice, Document $document): array
    {
        $set = $this->set($choice->key);

        return $set instanceof PeopleSetOfDocument ? $set->listPeopleForDocument($document) : $this->peopleWhileRenewable($choice);
    }

    /**
     * The key under which whether a person reads each of some documents is asked once for all the documents
     * that share it, worked out for the whole page at once (CNT-2): a set and the record it names, and, for a set
     * read with its document ({@see PeopleSetKey::readsWithDocument()}), whether the person is in it for that
     * document, which its part answers for every such document of the page in a fixed number of statements
     * ({@see PeopleSetOfDocument::listDocumentsContaining()}). So the permission function is asked once for each key, and
     * the cost of a page does not grow with its documents.
     *
     * @param  ?Person  $person  The person asking; null for a caller with none, who is in no such set.
     * @param  list<array{0: Document, 1: PeopleSetChoice}>  $documents  Each document for a set, with its set.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, string> The key, by the document's row key.
     */
    public function documentAskKeys(?Person $person, array $documents, \DateTimeImmutable $at): array
    {
        $ofDocument = [];
        $keys = [];
        foreach ($documents as [$document, $choice]) {
            $keys[$document->id] = self::askKey($choice);
            if ($choice->key->readsWithDocument()) {
                $ofDocument[$choice->key->value][] = $document;
            }
        }
        foreach ($ofDocument as $key => $alike) {
            $set = $this->set(PeopleSetKey::from($key));
            $read = $person !== null && $set instanceof PeopleSetOfDocument ? array_flip($set->listDocumentsContaining($person, $alike, $at)) : [];
            foreach ($alike as $document) {
                $keys[$document->id] .= isset($read[$document->id]) ? '/in' : '/out';
            }
        }

        return $keys;
    }

    /**
     * Which of some documents for a set hold a person in their audience at a moment, each read as
     * {@see containsForDocument()} reads one, at a cost that does not grow with the records the sets name: a set
     * read with its document asks its part once for every such document ({@see PeopleSetOfDocument::listDocumentsContaining()}),
     * a set chosen with records that its part reads for many at once ({@see PeopleSetOfRecords}) is asked once for
     * all its records, the sets decided by standing ({@see PeopleSetOfStatus}) share one reading of the person's
     * standing, and any other is asked once for each set and record.
     *
     * @param  Person  $person  The person.
     * @param  list<array{0: Document, 1: PeopleSetChoice}>  $documents  Each document for a set, with its set.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<int> The row keys of those whose set holds the person, in the order given.
     */
    public function documentsHolding(Person $person, array $documents, \DateTimeImmutable $at): array
    {
        $ofDocument = [];
        $records = [];
        $ofStanding = [];
        foreach ($documents as [$document, $choice]) {
            $set = $this->set($choice->key);
            if ($set instanceof PeopleSetOfStatus) {
                $ofStanding[$choice->key->value][$choice->recordId ?? ''] = $choice->recordId;
            } elseif ($set instanceof PeopleSetOfDocument) {
                $ofDocument[$choice->key->value][] = $document;
            } elseif ($set instanceof PeopleSetOfRecords && $choice->recordId !== null) {
                $records[$choice->key->value][$choice->recordId] = $choice->recordId;
            }
        }
        $held = [];
        foreach ($ofDocument as $key => $alike) {
            $set = $this->set(PeopleSetKey::from($key));
            foreach ($set instanceof PeopleSetOfDocument ? $set->listDocumentsContaining($person, $alike, $at) : [] as $documentKey) {
                $held['document/'.$documentKey] = true;
            }
        }
        $status = null;
        foreach ($ofStanding as $key => $ids) {
            $set = $this->set(PeopleSetKey::from($key));
            if ($set instanceof PeopleSetOfStatus) {
                $status ??= $set->getStatusAt($person, $at);
                foreach ($set->listRecordsForStatus($status, array_values($ids)) as $recordId) {
                    $held[$key.'/'.($recordId ?? '')] = true;
                }
            }
        }
        foreach ($records as $key => $ids) {
            $set = $this->set(PeopleSetKey::from($key));
            foreach ($set instanceof PeopleSetOfRecords ? $set->listRecordsContaining($person, array_values($ids), $at) : [] as $recordId) {
                $held[$key.'/'.$recordId] = true;
            }
        }
        $holding = [];
        foreach ($documents as [$document, $choice]) {
            $set = $this->set($choice->key);
            if ($set instanceof PeopleSetOfStatus) {
                $in = isset($held[self::askKey($choice)]);
            } elseif ($set instanceof PeopleSetOfDocument) {
                $in = isset($held['document/'.$document->id]);
            } elseif ($set instanceof PeopleSetOfRecords && $choice->recordId !== null) {
                $in = isset($held[self::askKey($choice)]);
            } else {
                $in = $held[self::askKey($choice)] ??= $this->containsWhileRenewable($choice, $person, $at);
            }
            if ($in) {
                $holding[] = $document->id;
            }
        }

        return $holding;
    }

    /**
     * The key {@see documentAskKeys()} gives a document for a set not read with its document, which needs nothing
     * read: the set and the record it names.
     *
     * @param  PeopleSetChoice  $choice  The set.
     */
    public static function askKey(PeopleSetChoice $choice): string
    {
        return $choice->key->value.'/'.($choice->recordId ?? '');
    }

    /**
     * The records each of some documents for a set read with its document follows, by their public ids, as its
     * part reads them ({@see PeopleSetOfDocument::getRecordsByDocument()}): what search holds a document to. None for any
     * other set.
     *
     * @param  PeopleSetChoice  $choice  The set.
     * @param  list<Document>  $documents  The documents.
     * @return array<int, list<string>> By the document's row key.
     */
    public function recordsOfDocuments(PeopleSetChoice $choice, array $documents): array
    {
        $set = $this->set($choice->key);

        return $set instanceof PeopleSetOfDocument ? $set->getRecordsByDocument($documents) : [];
    }

    /**
     * The records a person reaches at a moment in a set read with its document, by their public ids, as its part
     * reads them ({@see PeopleSetOfDocument::listRecordsContainingPerson()}): what search asks for them. None for any other set.
     *
     * @param  PeopleSetChoice  $choice  The set.
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<string>
     */
    public function listRecordsContainingPerson(PeopleSetChoice $choice, Person $person, \DateTimeImmutable $at): array
    {
        $set = $this->set($choice->key);

        return $set instanceof PeopleSetOfDocument ? $set->listRecordsContainingPerson($person, $at) : [];
    }

    /**
     * Whether a set can be chosen now with the record it names, as its part says: never a set nobody
     * registered.
     *
     * @param  PeopleSetChoice  $choice  The set, with the record it names.
     */
    public function choosable(PeopleSetChoice $choice): bool
    {
        return $this->set($choice->key)?->isChoosable($choice->recordId) ?? false;
    }

    /**
     * Everyone in a set now: nobody in a set nobody registered.
     *
     * @param  PeopleSetChoice  $choice  The set.
     * @return list<Person>
     */
    public function people(PeopleSetChoice $choice): array
    {
        return $this->set($choice->key)?->listPeople($choice->recordId) ?? [];
    }

    /**
     * Everyone in a set now, read while what it follows can still be renewed ({@see containsWhileRenewable()}):
     * the set's longer reading where it has one, and {@see people()} where it has none.
     *
     * @param  PeopleSetChoice  $choice  The set.
     * @return list<Person>
     */
    public function peopleWhileRenewable(PeopleSetChoice $choice): array
    {
        $set = $this->set($choice->key);

        return $set instanceof PeopleSetWhileRenewable ? $set->listPeopleWhileRenewable($choice->recordId) : $this->people($choice);
    }

    /**
     * Whether a set only grows, as its part says for the record it names ({@see PeopleSetGrowth}), or as
     * its key says where the part has no such reading.
     *
     * @param  PeopleSetChoice  $choice  The set.
     */
    public function isGrowOnly(PeopleSetChoice $choice): bool
    {
        return $this->onlyGrowing([$choice])[self::recordKey($choice)];
    }

    /**
     * The people who left a set now, where its part names them ({@see PeopleSetGrowth::listPeopleLeft()}): only
     * they leave whatever follows it. Null for a set whose part names none, which every person not in it
     * has left.
     *
     * @param  PeopleSetChoice  $choice  The set.
     * @return ?list<int> Their row keys; null where everyone not in the set has left it.
     */
    public function left(PeopleSetChoice $choice): ?array
    {
        $set = $this->set($choice->key);

        return $set instanceof PeopleSetGrowth ? $set->listPeopleLeft($choice->recordId) : null;
    }

    /**
     * Whether each of some sets only grows, as {@see isGrowOnly()} answers it for one, each set's part asked
     * once for all the ids of its own, so the cost is a fixed number of statements however many are asked.
     *
     * @param  list<PeopleSetChoice>  $choices  The sets.
     * @return array<string, bool> By {@see recordKey()}, each set asked.
     */
    public function onlyGrowing(array $choices): array
    {
        $ids = [];
        $answers = [];
        foreach ($choices as $choice) {
            $answers[self::recordKey($choice)] = $choice->key->isGrowOnly();
            if ($choice->recordId !== null && $this->set($choice->key) instanceof PeopleSetGrowth) {
                $ids[$choice->key->value][$choice->recordId] = true;
            }
        }
        foreach ($ids as $key => $wanted) {
            $set = $this->set(PeopleSetKey::from($key));
            if (! $set instanceof PeopleSetGrowth) {
                continue;
            }
            foreach ($set->listGrowOnlyRecords(array_map(strval(...), array_keys($wanted))) as $recordId => $grows) {
                $answers[$key.':'.$recordId] = $grows;
            }
        }

        return $answers;
    }

    /**
     * The name of the record a set names, as its part names it; null for a set that names none, a record
     * not on record, or a set nobody registered.
     *
     * @param  PeopleSetChoice  $choice  The set.
     */
    public function recordName(PeopleSetChoice $choice): ?string
    {
        return $this->recordNames([$choice])[self::recordKey($choice)] ?? null;
    }

    /**
     * The names of the records some sets name, each set's part asked once for all the ids of its own, so
     * the cost is a fixed number of statements however many sets are asked.
     *
     * @param  list<PeopleSetChoice>  $choices  The sets.
     * @return array<string, string> The name, by {@see recordKey()}; a set that names nothing on record is left out.
     */
    public function recordNames(array $choices): array
    {
        $ids = [];
        foreach ($choices as $choice) {
            if ($choice->recordId !== null) {
                $ids[$choice->key->value][$choice->recordId] = true;
            }
        }
        $names = [];
        foreach ($ids as $key => $wanted) {
            $set = $this->set(PeopleSetKey::from($key));
            foreach ($set?->getRecordNames(array_map(strval(...), array_keys($wanted))) ?? [] as $recordId => $name) {
                $names[$key.':'.$recordId] = $name;
            }
        }

        return $names;
    }

    /**
     * How {@see recordNames()} names the record of a set.
     *
     * @param  PeopleSetChoice  $choice  The set.
     */
    public static function recordKey(PeopleSetChoice $choice): string
    {
        return $choice->key->value.':'.($choice->recordId ?? '');
    }

    /**
     * The set registered under a key, made once.
     *
     * @param  PeopleSetKey  $key  The set.
     *
     * @throws \LogicException When what a maker made is another set, or reads with a document where its key says
     *                         otherwise.
     */
    private function set(PeopleSetKey $key): ?PeopleSet
    {
        if (isset($this->made[$key->value])) {
            return $this->made[$key->value];
        }
        $maker = $this->makers[$key->value] ?? null;
        if ($maker === null) {
            return null;
        }
        $set = $maker();
        if ($set->key() !== $key) {
            throw new \LogicException("The set registered as {$key->value} answers as {$set->key()->value}.");
        }
        if ($set instanceof PeopleSetOfDocument !== $key->readsWithDocument()) {
            throw new \LogicException("The set registered as {$key->value} is read with a document only where its key says so.");
        }

        return $this->made[$key->value] = $set;
    }
}
