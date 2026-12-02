<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Contracts\Includes\GivenToSome;
use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Documents\DocumentInclude;
use App\Http\Resources\Documents\DocumentVersionList;
use App\Models\Documents\Document;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A document's versions as an include of its read (docs/design.md API-25, R577, CNT-4): the first page of every
 * version, the first first, fifty to a page, which listDocumentVersions goes on from. Both build their page here, so
 * a page and its cursor are the same wherever they are read. Its list is public and refuses in its own code a
 * caller who may not read the versions of a document that need not be signed, so it declares no permission and
 * gives itself only to a caller who reads them ({@see DocumentBook::readsVersions()}).
 */
final readonly class DocumentVersionsInclude implements GivenToSome, RecordInclude
{
    /** How many versions the include holds, as the document's page shows a page of them. */
    public const int SIZE = 50;

    /** The most statements a page is read in, its total included. */
    private const int STATEMENTS = 8;

    /**
     * @param  DocumentBook  $book  The versions, and who reads them.
     * @param  DocumentAnswers  $answers  The answer for each.
     */
    public function __construct(
        private DocumentBook $book,
        private DocumentAnswers $answers,
    ) {}

    /**
     * One page of the document's versions, the first first.
     *
     * @param  Document  $document  The document.
     * @param  PageRequest  $page  The page asked for.
     * @return DocumentVersionList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Document $document, PageRequest $page): DocumentVersionList|Refusal
    {
        $versions = $this->book->versions($document, $page);

        return $versions instanceof Refusal ? $versions : new DocumentVersionList($this->answers->versions($document, $versions->items), $versions->nextCursor, $versions->previousCursor, $versions->totalSize, $versions->totalSizeIsMore);
    }

    /**
     * Its name: versions.
     */
    #[\Override]
    public function name(): DocumentInclude
    {
        return DocumentInclude::Versions;
    }

    /**
     * None: its list is public, and {@see givenTo()} decides.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [];
    }

    /**
     * It asks no reauthentication, as the list asks none.
     */
    #[\Override]
    public function reauthentication(): Reauthentication
    {
        return Reauthentication::None;
    }

    /**
     * None: its list is public and asks no scope.
     *
     * @return list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return [];
    }

    /**
     * None: the list names no private class of a person.
     */
    #[\Override]
    public function namesClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The versions, who made each and the keys among them, read once for the page however many it holds. Two more
     * count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return self::STATEMENTS;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function continuedBy(): string
    {
        return 'listDocumentVersions';
    }

    /**
     * Fifty, as the document's page shows its versions.
     */
    #[\Override]
    public function size(): int
    {
        return self::SIZE;
    }

    /**
     * None: it is a list.
     */
    #[\Override]
    public function resource(): ?string
    {
        return null;
    }

    /**
     * Whether the caller reads the document's versions, as its list refuses them: anyone for a document that must
     * be signed, and otherwise a caller who reads every document or a steward who writes it.
     *
     * @param  object  $record  The document, a {@see Document}.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function givenTo(object $record, Caller $caller): bool
    {
        return $record instanceof Document && $this->book->readsVersions($caller, $record);
    }

    /**
     * The first page of the versions, with the list's total.
     *
     * @param  object  $record  The document, a {@see Document}.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \LogicException When the record is not a document.
     */
    #[\Override]
    public function give(object $record, Caller $caller): DocumentVersionList|Refusal
    {
        if (! $record instanceof Document) {
            throw new \LogicException('The versions are an include of a document.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true));
    }
}
