<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Contracts\Authorizer;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Support\Api\Caller;
use App\Support\Api\TokenChoice;
use App\Support\Documents\DocumentForAudience;
use App\Support\PeopleSets\PeopleSets;
use Psr\Clock\ClockInterface;

/**
 * Which of some documents a caller reads by their audience (docs/design.md CNT-1, CNT-2), the rule of
 * {@see DocumentRepository::refusalToRead()} without a steward's own reading, asked once for each audience among them.
 * It stands apart from the book so that the lists a program and a certification carry ({@see AttachedDocuments})
 * ask the same rule, and the book answers through it.
 */
final readonly class ReadableDocuments
{
    /**
     * @param  Authorizer  $permissions  Whether a caller reads every document, or reaches one for a set.
     * @param  DocumentVersions  $versions  Who each document is for.
     * @param  PeopleSets  $sets  Which documents of a page for a set read with its document a person is in the set of.
     * @param  PersonRepository  $people  The caller's person.
     * @param  ClockInterface  $clock  The moment a person's place in a set is read at.
     */
    public function __construct(
        private Authorizer $permissions,
        private DocumentVersions $versions,
        private PeopleSets $sets,
        private PersonRepository $people,
        private ClockInterface $clock,
    ) {}

    /**
     * Whether the caller reads every document, retired ones and those for any set included: they hold the
     * permission to read every document, or to manage documents, for every record, live now.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function readsEvery(Caller $caller): bool
    {
        return $this->permissions->checkAllRecords($caller, Permission::MessagesDocumentView) === true
            || $this->permissions->checkAllRecords($caller, Permission::MessagesDocumentEdit) === true;
    }

    /**
     * Of some documents, those the caller reads by their audience: every one to a caller who reads every
     * document, a retired one to nobody else, one for everyone to anyone, and one for a set to a caller the
     * permission function reaches by the permission to read documents, asked once for each key of
     * {@see askKeys()}.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Document>  $documents  The documents.
     * @param  array<int, DocumentVersion>  $current  The version each stands at, by its row key.
     * @return list<Document> Those the caller may read, in the order given.
     */
    public function among(Caller $caller, array $documents, array $current): array
    {
        if ($documents === [] || $this->readsEvery($caller)) {
            return $documents;
        }
        $scoped = ! TokenChoice::admits($caller, Permission::MessagesDocumentMineView, false);
        $reached = [];
        $keys = $scoped ? [] : $this->askKeys($caller, $documents, $current);

        return array_values(array_filter($documents, function (Document $document) use ($caller, $current, $scoped, $keys, &$reached): bool {
            if ($document->retired_at !== null) {
                return false;
            }
            $audience = $this->versions->audienceOf($document, $current[$document->id]);
            if ($audience === null) {
                return true;
            }

            return ! $scoped && ($reached[$keys[$document->id]] ??= $this->permissions->checkRecord($caller, Permission::MessagesDocumentMineView, new DocumentForAudience($document, $current[$document->id], $audience)) === true);
        }));
    }

    /**
     * Whether the caller is in the audience of each of some documents (CNT-2), by the audience alone, whatever
     * else they may read: true for a document for everyone; for one for a set, whether the caller's person is in
     * it, read as the permission function reads a plain member's place in it ({@see PeopleSets::documentsHolding()},
     * at a cost that does not grow with the documents); false for a caller with no person, and false for a retired
     * document.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Document>  $documents  The documents.
     * @param  array<int, DocumentVersion>  $current  The version each stands at, by its row key.
     * @return array<int, bool> By the document's row key.
     */
    public function inAudience(Caller $caller, array $documents, array $current): array
    {
        $answers = [];
        $forSets = [];
        foreach ($documents as $document) {
            $audience = $document->retired_at === null ? $this->versions->audienceOf($document, $current[$document->id]) : null;
            $answers[$document->id] = $document->retired_at === null && $audience === null;
            if ($audience !== null) {
                $forSets[] = [$document, $audience];
            }
        }
        // The caller's person is read only where a document is for a set.
        $person = $forSets === [] || $caller->personId === null ? null : $this->people->find($caller->personId->value);
        if ($person !== null) {
            foreach ($this->sets->documentsHolding($person, $forSets, \DateTimeImmutable::createFromInterface($this->clock->now())) as $key) {
                $answers[$key] = true;
            }
        }

        return $answers;
    }

    /**
     * The key under which the permission function is asked once for all the documents of a page that share it
     * ({@see PeopleSets::documentAskKeys()}): each document for a set, worked out for the whole page at once, so
     * the cost of a page does not grow with the documents for a set read with its document. A document for
     * everyone, or retired, has none.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Document>  $documents  The page's documents.
     * @param  array<int, DocumentVersion>  $current  The version each stands at, by its row key.
     * @return array<int, string> By the document's row key.
     */
    public function askKeys(Caller $caller, array $documents, array $current): array
    {
        $forSets = [];
        foreach ($documents as $document) {
            $audience = $document->retired_at === null ? $this->versions->audienceOf($document, $current[$document->id]) : null;
            if ($audience !== null) {
                $forSets[] = [$document, $audience];
            }
        }
        if ($forSets === []) {
            return [];
        }
        // The caller's person is read only where a document of the page is for a set read with its document.
        $followed = array_filter($forSets, static fn (array $pair): bool => $pair[1]->key->readsWithDocument()) !== [];
        $person = $caller->personId === null || ! $followed ? null : $this->people->find($caller->personId->value);

        return $this->sets->documentAskKeys($person, $forSets, \DateTimeImmutable::createFromInterface($this->clock->now()));
    }
}
