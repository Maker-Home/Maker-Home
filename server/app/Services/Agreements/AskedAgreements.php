<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Support\Agreements\AgreementReaders;
use App\Support\PeopleSets\PeopleSets;

/**
 * Whether an agreement is asked of a person (docs/design.md AGR-4, CNT-7, P6): the one place the rule is
 * kept. An agreement is asked of a person while that person may read it as its audience: everyone, or the
 * people in its set, read as a document's audience is read ({@see PeopleSets::containsForDocument()}), the
 * holders of a certification while it can still be renewed included. A person not on record is asked only what
 * is for everyone. Nothing is stored: the set is read when asked, so a narrowed audience stops asking at once
 * and a widened one asks at once.
 *
 * Being asked and being current are two details: currency is {@see AgreementSignatures}' alone, and what anything
 * owes is what is asked and not current.
 */
final readonly class AskedAgreements
{
    /**
     * @param  PeopleSets  $sets  Who is in the set an agreement is for.
     */
    public function __construct(
        private PeopleSets $sets,
    ) {}

    /**
     * The agreements asked of one person at a moment, in their order. An agreement for everyone costs nothing;
     * those for a set are read once for each set, however many records the sets name
     * ({@see PeopleSets::documentsHolding()}).
     *
     * @template T of Document
     *
     * @param  ?Person  $person  The person; null for one not on record, who is asked only what is for everyone.
     * @param  list<T>  $agreements  The agreements.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<T>
     */
    public function of(?Person $person, array $agreements, \DateTimeImmutable $at): array
    {
        $forSets = [];
        foreach ($agreements as $agreement) {
            $audience = $agreement->audience();
            if ($audience !== null) {
                $forSets[] = [$agreement, $audience];
            }
        }
        if ($forSets === []) {
            return $agreements;
        }
        if ($person === null) {
            return array_values(array_filter($agreements, static fn (Document $agreement): bool => $agreement->audience() === null));
        }
        $held = array_flip($this->sets->documentsHolding($person, $forSets, $at));

        return array_values(array_filter($agreements, static fn (Document $agreement): bool => $agreement->audience() === null || isset($held[$agreement->id])));
    }

    /**
     * Whether each of some agreements is asked of each of some people, read for a batch as {@see readersOf()} reads
     * the sets.
     *
     * @param  list<Person>  $people  The people.
     * @param  list<Document>  $agreements  The agreements.
     * @return array<int, array<int, bool>> By the person's row key, then the agreement's.
     */
    public function ofEach(array $people, array $agreements): array
    {
        $readers = $this->readersOf($agreements);
        $asked = [];
        foreach ($people as $person) {
            foreach ($agreements as $agreement) {
                $asked[$person->id][$agreement->id] = $readers->asked($person, $agreement);
            }
        }

        return $asked;
    }

    /**
     * Whom each of some agreements is asked of, for a run over any number of people: one reading of the set of each
     * agreement for a set, as the set stands now, so a report for a past day reads the audience at its run. An
     * agreement for everyone costs nothing, and agreements that share a set not read with its document share its
     * reading.
     *
     * @param  list<Document>  $agreements  The agreements.
     */
    public function readersOf(array $agreements): AgreementReaders
    {
        $inSet = [];
        $read = [];
        foreach ($agreements as $agreement) {
            $audience = $agreement->audience();
            if ($audience === null) {
                continue;
            }
            $shared = $audience->key->readsWithDocument() ? null : PeopleSets::askKey($audience);
            if ($shared !== null && isset($read[$shared])) {
                $inSet[$agreement->id] = $read[$shared];

                continue;
            }
            $members = [];
            foreach ($this->sets->peopleForDocument($audience, $agreement) as $member) {
                $members[$member->id] = true;
            }
            $inSet[$agreement->id] = $members;
            if ($shared !== null) {
                $read[$shared] = $members;
            }
        }

        return new AgreementReaders($inSet);
    }

    /**
     * The row keys of the agreements in use, each a document that must be signed and is not retired, that are
     * asked of a person at a moment: the short list a page of the person's agreements is read within.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<int>
     */
    public function inUseAskedOf(Person $person, \DateTimeImmutable $at): array
    {
        /** @var list<Document> $inUse */
        $inUse = array_values(Document::query()->where('signing', true)->whereNull('retired_at')->orderBy('id')->get()->all());

        return array_map(static fn (Document $agreement): int => $agreement->id, $this->of($person, $inUse, $at));
    }
}
