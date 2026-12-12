<?php

declare(strict_types=1);

namespace App\Contracts\Search;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Support\Api\Caller;
use App\Support\Audit\ChangedRecord;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchResult;
use App\Support\Search\SearchSources;

/**
 * What one part offers search of one type of record (docs/design.md ADM-13, D212): added in its own
 * service provider through {@see SearchSources::add()}, one source for each group. The search part names
 * no part, and the engine names no type: a source says everything about its type.
 *
 * A source keeps three rules. A document holds recorded facts only (P6), and of a person only the name and,
 * where they are searched, the contact details: never a field of another visibility class. An ask is made
 * only for a caller who may list the type, matches only fields that caller sees for every record, and
 * carries the conditions that hold what that caller may see, so the words typed change nothing of them.
 * And the lines are the final check: each is read from the record through the reader its own operation
 * uses, as this caller, so a document that is stale or wrong shows nothing the caller could not read.
 */
interface SearchSource
{
    /**
     * The group its records are found under.
     */
    public function group(): SearchGroup;

    /**
     * The permissions its group asks, the every-record key first and its mine twin where a relationship gives
     * it, by whose area a personal token its person narrowed is asked the group
     * at all (API-18). The source still asks what the caller may see itself.
     *
     * @return list<Permission>
     */
    public function permissions(): array;

    /**
     * The collection its documents are kept in, with its fields.
     */
    public function collection(): SearchCollection;

    /**
     * The types of record, as the audit trail names them, whose changes may change one of its documents:
     * its own type, and the types whose fields its documents copy, such as a person's for an invoice that
     * names its payer.
     *
     * @return list<string>
     */
    public function watches(): array;

    /**
     * The ids of its documents a changed record feeds, whether each document is to be written or removed:
     * the record's own for a record of its type, those of the records that copy a field of it otherwise.
     * It reads and never writes, inside the transaction that made the change.
     *
     * @param  ChangedRecord  $record  A record of a type it watches.
     * @return list<string>
     */
    public function listFedBy(ChangedRecord $record): array;

    /**
     * The id of every record that should have a document now, in the byte order of the ids, a page at a time.
     *
     * @param  ?string  $after  The last id of the page before; null for the first page.
     * @param  int  $limit  The most to answer, from 1.
     * @return list<string>
     */
    public function listIds(?string $after, int $limit): array;

    /**
     * The documents of some records as they should be now. An id that should have no document, because its
     * record is gone, merged or otherwise not to be found, has none here, and its document is removed.
     *
     * @param  list<string>  $ids  The records' public ids.
     * @return list<SearchDocument>
     */
    public function getDocuments(array $ids): array;

    /**
     * The ask for a caller's words, with the fields that caller may search and the conditions that hold
     * what the caller may see; null where the caller may not search this type.
     *
     * @param  Caller  $caller  Who asked.
     * @param  string  $words  The words typed.
     * @param  int  $limit  The most documents to ask for.
     * @param  int  $offset  How many of the best to pass over first.
     */
    public function getQuery(Caller $caller, string $words, int $limit, int $offset): ?SearchQuery;

    /**
     * The lines for some documents found, in their order: the final check. Each is read from the record
     * through the reader the record's own operation uses, as this caller, and a record that reader would not
     * give makes no line. A line marks the words that matched, as each hit names them.
     *
     * @param  Caller  $caller  Who asked.
     * @param  list<SearchHit>  $hits  The documents found, best first.
     * @return list<SearchResult>
     */
    public function listLines(Caller $caller, array $hits): array;
}
