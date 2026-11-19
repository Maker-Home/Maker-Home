<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page as ListPage;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Api\TokenChoice;
use App\Support\Documents\DocumentChange;
use App\Support\Documents\DocumentForAudience;
use App\Support\Documents\DocumentWriting;
use App\Support\Notifications\RecordNames;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The documents and their versions (docs/design.md CNT-1, CNT-2, CNT-4, CNT-6, CNT-7): the one place a document
 * is made, published, changed, retired, found and listed, and the one place it is asked who may read one
 * ({@see refusalToRead()}). Who may change one is the permission function's; each change is audited. The documents there were before are entered by hand through the same operations, since
 * the system they come from gives no way to read them (CNT-6).
 *
 * A document is made with its first version, so every document has one: the newest is the document as it stands. A
 * new title or body is published as a new version holding them and the document's files as they stand, with
 * who made it, and a text that is the current one again writes nothing ({@see DocumentVersions}). A version is
 * written under a lock on its document, the one its files and its retirement take, so two at once are numbered
 * one after the other and neither is lost; one that names the version it was made from is refused once the
 * document has moved past it, so an admin who edited a document that changed meanwhile is told, and
 * overwrites nothing. Who may read a document and whether it is listed in the menu are properties of the
 * document, changed under the same lock and in no version. An audience names a set of people from the registry
 * of sets ({@see PeopleSets}), with the plan or role the set names, which the set must say can be chosen when it
 * is chosen; a document with no set is for everyone.
 *
 * Retiring a document removes its files and keeps the document and every version of it: it is shown to nobody
 * then but the admins who read every document, and is changed no more. Where it held files, taking them off is a
 * version of its own. A document retired already is answered as it is.
 */
final readonly class DocumentBook
{
    /** The most documents one call reads to fill a page of a list kept to what a caller may see. */
    private const int SCAN_LIMIT = 2000;

    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  CursorPager  $pager  Documents the lists.
     * @param  PeopleSets  $sets  The sets an audience may name.
     * @param  DocumentFiles  $files  Removes a retired document's files, and lists a document's files for a version.
     * @param  DocumentVersions  $versions  Writes and reads the versions, and reads who may read a document.
     * @param  ClockInterface  $clock  The time a document is retired.
     * @param  PermissionAnswer  $permissions  Whether a caller reads every document, or reaches one for a set.
     * @param  RecordNames  $names  The names of the plans and roles a refusal names.
     */
    public function __construct(
        private ConnectionInterface $database,
        private CursorPager $pager,
        private PeopleSets $sets,
        private DocumentFiles $files,
        private DocumentVersions $versions,
        private ClockInterface $clock,
        private PermissionAnswer $permissions,
        private RecordNames $names,
    ) {}

    /**
     * Make a document with its first version.
     *
     * @param  DocumentWriting  $writing  What it says.
     * @param  ?PeopleSetChoice  $audience  Who may read it; null for everyone.
     * @param  bool  $inMenu  Whether it is listed on the portal's Documents list; every document is while the
     *                        migration that keeps it is pending.
     * @param  ?Person  $by  The person making it; null for an integration key.
     * @return Document|Refusal A refusal with code `unknownReference` naming `audience` for a set nobody
     *                          answers, or a plan or role that is not on record.
     */
    public function create(DocumentWriting $writing, ?PeopleSetChoice $audience, bool $inMenu, ?Person $by): Document|Refusal
    {
        $refused = $this->refusalOfAudience($audience);
        if ($refused !== null) {
            return $refused;
        }

        return $this->database->transaction(function () use ($writing, $audience, $inMenu, $by): Document {
            $document = new Document(['retired_at' => null]);
            if ($this->versions->keptOnDocument()) {
                $document->fill(['audience_set' => $audience?->key->value, 'audience_record' => $audience?->recordId, 'in_menu' => $inMenu]);
            }
            $document->save();
            $this->versions->write($document, $writing, 1, $by, [], $audience);

            return $document;
        });
    }

    /**
     * Publish a new text of a document: the next version, holding the title and the body given and the
     * document's files as they stand, under the person who wrote it. A text that is the current one again
     * writes nothing.
     *
     * @param  Document  $document  The document.
     * @param  DocumentWriting  $writing  The whole text.
     * @param  ?int  $fromVersion  The number of the version it was written from; null where none was named.
     * @param  ?Person  $by  The person publishing it; null for an integration key.
     * @return DocumentVersion|Refusal The version the document stands at after it; a refusal with code
     *                                 `documentRetired` for a retired document, or `documentChangedSince` for a
     *                                 text written from a version the document has moved past.
     */
    public function publish(Document $document, DocumentWriting $writing, ?int $fromVersion, ?Person $by): DocumentVersion|Refusal
    {
        return $this->database->transaction(function () use ($document, $writing, $fromVersion, $by): DocumentVersion|Refusal {
            $locked = DocumentFiles::lock($document);
            if ($locked->retired_at !== null) {
                return DocumentFiles::retired();
            }
            $current = $this->versions->current($locked);
            if ($fromVersion !== null && $fromVersion !== $current->number) {
                return self::changedSince($current->number);
            }
            if ($writing->sameAs(DocumentVersions::writingOf($current))) {
                return $current;
            }

            return $this->versions->write($locked, $writing, $current->number + 1, $by, $this->files->of($locked), $this->versions->audienceOf($locked, $current));
        });
    }

    /**
     * Change a document's properties, who may read it and whether it is listed, each sent and nothing else,
     * through the document's own audit path. No version is written.
     *
     * @param  Document  $document  The document; it is given the stored values after the change.
     * @param  DocumentChange  $change  What changes.
     * @return Document|Refusal The document; a refusal with code `documentRetired` for a retired document, or
     *                          `unknownReference` naming `audience` as {@see create()} refuses it.
     *
     * @throws \LogicException While the migration that keeps the properties on the document is pending, which
     *                         the operation refuses before it comes here.
     */
    public function change(Document $document, DocumentChange $change): Document|Refusal
    {
        if (! $this->versions->keptOnDocument()) {
            throw new \LogicException('A document\'s properties are changed once they are kept on the document.');
        }
        $refused = $change->setsAudience ? $this->refusalOfAudience($change->audience) : null;
        if ($refused !== null) {
            return $refused;
        }

        return $this->database->transaction(function () use ($document, $change): Document|Refusal {
            $locked = DocumentFiles::lock($document);
            if ($locked->retired_at !== null) {
                return DocumentFiles::retired();
            }
            if ($change->setsAudience) {
                $locked->audience_set = $change->audience?->key->value;
                $locked->audience_record = $change->audience?->recordId;
            }
            if ($change->inMenu !== null) {
                $locked->in_menu = $change->inMenu;
            }
            if ($locked->isDirty()) {
                $locked->save();
            }
            $document->setRawAttributes($locked->getAttributes(), true);

            return $document;
        });
    }

    /**
     * Retire a document: its files are removed, as a version of their own where it held any, and it is shown
     * to nobody but the admins who manage documents. A document retired already is left as it is.
     *
     * @param  Document  $document  The document; it is given the stored values after the change.
     * @param  ?Person  $by  The person retiring it; null for an integration key.
     */
    public function retire(Document $document, ?Person $by): Document
    {
        return $this->database->transaction(function () use ($document, $by): Document {
            $locked = DocumentFiles::lock($document);
            if ($locked->retired_at === null) {
                if ($this->files->removeAllOf($locked) > 0) {
                    $this->versions->next($locked, $by, []);
                }
                $locked->retired_at = CarbonImmutable::instance($this->clock->now());
                $locked->save();
            }
            $document->setRawAttributes($locked->getAttributes(), true);

            return $document;
        });
    }

    /**
     * A document by its public id, retired or not; null for none.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Document
    {
        return Document::query()->where('public_id', $publicId)->first();
    }

    /**
     * A document as a path names it: the document for a set of people while it is shown to one, and otherwise its
     * plain record (a document for everyone, or a retired document), which no relationship reaches.
     *
     * @param  Document  $document  The document.
     */
    public function inPath(Document $document): Document|DocumentForAudience
    {
        if ($document->retired_at !== null) {
            return $document;
        }
        $current = $this->versions->current($document);
        $audience = $this->versions->audienceOf($document, $current);

        return $audience === null ? $document : new DocumentForAudience($document, $current, $audience);
    }

    /**
     * The version a document stands at: its newest.
     *
     * @param  Document  $document  The document.
     *
     * @throws \LogicException When it has none, which a document made here never lacks.
     */
    public function current(Document $document): DocumentVersion
    {
        return $this->versions->current($document);
    }

    /**
     * The version each of some documents stands at ({@see DocumentVersions::currentOf()}).
     *
     * @param  list<Document>  $documents  The documents.
     * @return array<int, DocumentVersion> By the documents' row keys.
     *
     * @throws \LogicException When a document has no version, which a document made here never lacks.
     */
    public function currentOf(array $documents): array
    {
        return $this->versions->currentOf($documents);
    }

    /**
     * One version of a document by its number, or null.
     *
     * @param  Document  $document  The document.
     * @param  int  $number  The number.
     */
    public function findVersion(Document $document, int $number): ?DocumentVersion
    {
        return DocumentVersion::query()->where('document_id', $document->id)->where('number', $number)->first();
    }

    /**
     * One page of a document's versions, the first first.
     *
     * @param  Document  $document  The document.
     * @param  PageRequest  $request  The page of the list asked for.
     * @return ListPage<DocumentVersion>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function versions(Document $document, PageRequest $request): ListPage|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = DocumentVersion::query()->where('document_id', $document->id)->orderBy('number');

        /** @var ListPage<DocumentVersion>|Refusal */
        return $this->pager->page($query, $request);
    }

    /**
     * Whether the caller reads every document, retired ones and those for any set included: they hold the
     * permission to read every document, or to manage documents, for the operation, live now. A caller who may
     * write a document reads it, since every write answers the document whole; a role that manages documents
     * holds the permission to read every one by its levels, and a key that is given the one is given the other
     * here.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function readsEvery(Caller $caller): bool
    {
        return $this->permissions->forOperation($caller, Permission::MessagesDocumentViewAll) === true
            || $this->changesAny($caller);
    }

    /**
     * Whether the caller may change documents: they hold the permission to manage them for the operation.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function changesAny(Caller $caller): bool
    {
        return $this->permissions->forOperation($caller, Permission::MessagesDocumentManage) === true;
    }

    /**
     * Why the caller may not read a document, asked in one order, the one place it is asked (docs/design.md
     * CNT-1, CNT-2, CNT-3, API-18): null where they may.
     *
     * 1. A retired document is read by a caller who reads every document, and is not found to anyone else.
     * 2. A document for everyone is read by every caller, with no credential, a personal token, a link's
     *    token or any key.
     * 3. A document for a set of people is read by a caller who reads every document. A link's token, issued
     *    for one record, is refused `scopeExcludes`. A caller whom the permission function reaches by the
     *    permission to read documents, which it gives to the people in the set, reads it: a personal token
     *    reads it as its person does (API-18). Anyone else, a caller with no credential included, is refused
     *    `audienceExcludes`, naming the set: a document is no person's record and its being there is no
     *    secret, so the refusal is not counted as a permission refused.
     *
     * A file obeys its document, so it is asked of the file's document.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Document  $document  The document.
     * @param  ?DocumentVersion  $current  The version it stands at, where the caller has it.
     */
    public function refusalToRead(Caller $caller, Document $document, ?DocumentVersion $current = null): ?Refusal
    {
        if ($document->retired_at !== null) {
            return $this->readsEvery($caller) ? null : StandardRefusals::notFound();
        }
        $current ??= $this->versions->current($document);
        $audience = $this->versions->audienceOf($document, $current);
        if ($audience === null || $this->readsEvery($caller)) {
            return null;
        }
        if (! TokenChoice::admits($caller, Permission::MessagesDocumentRead, false)) {
            return StandardRefusals::scopeExcludes();
        }
        $answer = $this->permissions->forRecord($caller, Permission::MessagesDocumentRead, new DocumentForAudience($document, $current, $audience));
        if ($answer === true) {
            return null;
        }

        return $answer->code === RefusalCode::AudienceExcludes ? $answer : $this->outside($audience);
    }

    /**
     * One page of the documents the caller may read ({@see refusalToRead()}), by the title of the version each
     * stands at, then by when it was made; the cursor carries both. A retired document is listed only to a
     * caller who reads every document. Whether the caller reaches a document for a set hangs on the set alone,
     * so the permission function is asked once for each set among them: each document is read in that order,
     * and kept where the caller may read it, until the page is full or a call has read as many as it may,
     * when the cursor goes on from the last read.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PageRequest  $request  The page of the list asked for.
     * @param  ?bool  $inMenu  True for only the documents listed in the menu, false for only those that are
     *                         not, a retired one among them; null for both.
     * @return ListPage<Document>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function readable(Caller $caller, PageRequest $request, ?bool $inMenu): ListPage|Refusal
    {
        if ($this->readsEvery($caller)) {
            return $this->every($request, $inMenu);
        }
        $query = $this->listed($inMenu);
        $query->whereNull('documents.retired_at');
        if (! TokenChoice::admits($caller, Permission::MessagesDocumentRead, false)) {
            $query->whereNull($this->versions->keptOnDocument() ? 'documents.audience_set' : 'document_versions.audience_set');

            /** @var ListPage<Document>|Refusal */
            return $this->pager->page($query, $request);
        }
        $reached = [];

        return $this->pageKeptTo($query, $request, function (Document $document, DocumentVersion $current) use ($caller, &$reached): bool {
            $audience = $this->versions->audienceOf($document, $current);
            if ($audience === null) {
                return true;
            }

            return $reached[$audience->key->value.'/'.$audience->recordId] ??= $this->permissions->forRecord($caller, Permission::MessagesDocumentRead, new DocumentForAudience($document, $current, $audience)) === true;
        });
    }

    /**
     * One page of every document, retired ones included, in the order of {@see readable()}: the list as a caller
     * who reads every document is given it, and as the sample set reads it to find what it made before.
     *
     * @param  PageRequest  $request  The page of the list asked for.
     * @param  ?bool  $inMenu  True for only the documents listed in the menu, false for only those that are
     *                         not, a retired one among them; null for both.
     * @return ListPage<Document>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function every(PageRequest $request, ?bool $inMenu = null): ListPage|Refusal
    {
        /** @var ListPage<Document>|Refusal */
        return $this->pager->page($this->listed($inMenu), $request);
    }

    /**
     * One page of a list of documents kept to what a caller may read: each document is read in the list's
     * order and kept where the caller may read it, until the page is full or a call has read as many as it
     * may, when the cursor goes on from the last read.
     *
     * @param  Builder<Model>  $query  The list of documents, filtered and ordered.
     * @param  PageRequest  $request  The page of the list asked for.
     * @param  Closure(Document, DocumentVersion): bool  $kept  Whether the caller may read a document, standing at a version.
     * @return ListPage<Document>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    private function pageKeptTo(Builder $query, PageRequest $request, Closure $kept): ListPage|Refusal
    {
        $cursor = null;
        if ($request->cursor !== null) {
            $cursor = $this->pager->open($request->cursor);
            if ($cursor === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        $page = [];
        $read = 0;
        while (true) {
            $chunk = min(self::SCAN_LIMIT - $read, max($request->limit, 100));
            try {
                $paginator = (clone $query)->cursorPaginate($chunk, ['*'], 'cursor', $cursor);
            } catch (\UnexpectedValueException) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
            /** @var list<Document> $rows */
            $rows = array_values($paginator->items());
            $read += count($rows);
            $current = $this->currentOf($rows);
            foreach ($rows as $index => $document) {
                if (! $kept($document, $current[$document->id])) {
                    continue;
                }
                $page[] = $document;
                if (count($page) === $request->limit) {
                    $last = $index === count($rows) - 1 && ! $paginator->hasMorePages();

                    return new ListPage($page, $last ? null : $this->pager->seal($this->pager->cursorAfter($paginator, $document)));
                }
            }
            $next = $paginator->hasMorePages() && $rows !== [] ? $this->pager->cursorAfter($paginator, $rows[count($rows) - 1]) : null;
            if ($next === null) {
                return new ListPage($page, null);
            }
            if ($read >= self::SCAN_LIMIT) {
                return new ListPage($page, $this->pager->seal($next));
            }
            $cursor = $next;
        }
    }

    /**
     * Whether a document's audience can still be chosen as it stands: for everyone, or a set whose part says
     * the plan or role it names can be chosen now. A document whose audience names a role since retired, or a
     * plan no longer on record, is shown to nobody but the admins who manage documents.
     *
     * @param  ?PeopleSetChoice  $audience  The audience; null for everyone.
     */
    public function audienceInUse(?PeopleSetChoice $audience): bool
    {
        return $audience === null || $this->sets->choosable($audience);
    }

    /**
     * Why an audience cannot be chosen: a set nobody answers, or one whose part says the plan or role it
     * names cannot be chosen now; null when it can, and for everyone.
     *
     * @param  ?PeopleSetChoice  $audience  The audience; null for everyone.
     */
    private function refusalOfAudience(?PeopleSetChoice $audience): ?Refusal
    {
        if ($audience === null) {
            return null;
        }
        if (! in_array($audience->key, $this->sets->keys(), true)) {
            return self::unknownAudience('No part answers that set of people.');
        }

        return $this->sets->choosable($audience) ? null : self::unknownAudience('No '.($audience->key->recordType()->value ?? 'record').' in use has that id.');
    }

    /**
     * The refusal of a change made from a version the document has moved past.
     *
     * @param  int  $current  The number of the version the document stands at.
     */
    private static function changedSince(int $current): Refusal
    {
        return new Refusal(RefusalCode::DocumentChangedSince, 'This document was changed since you opened it. Open it again, then make your change there.', "The change names a version the document has moved past; it stands at version {$current}.", ['fromVersion' => 'The document has moved past this version.']);
    }

    /**
     * The refusal of an audience that names nothing on record.
     *
     * @param  string  $why  What is wrong with it.
     */
    private static function unknownAudience(string $why): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, 'That audience names nothing on record.', 'audience names a set or a record that is not on record.', ['audience' => $why]);
    }

    /**
     * Every document, each with the title of the version it stands at, kept to those listed in the menu or
     * those not as asked, and ordered by that title, then by when it was made. A document is listed while it
     * is not retired and says so; every document not retired is while the migration that keeps the property on
     * the document is pending.
     *
     * @param  ?bool  $inMenu  True for only the documents listed, false for only those that are not; null for both.
     * @return Builder<Model>
     */
    private function listed(?bool $inMenu): Builder
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Document::query()->join('document_versions', 'document_versions.document_id', '=', 'documents.id')
            ->select(['documents.*', 'document_versions.title as current_title']);
        DocumentVersions::newest($query->getQuery());
        $kept = $this->versions->keptOnDocument();
        if ($inMenu === true) {
            $query->whereNull('documents.retired_at');
            if ($kept) {
                $query->where('documents.in_menu', true);
            }
        } elseif ($inMenu === false) {
            $query->where(static function (Builder $notListed) use ($kept): void {
                $notListed->whereNotNull('documents.retired_at');
                if ($kept) {
                    $notListed->orWhere('documents.in_menu', false);
                }
            });
        }

        return $query->orderBy('current_title')->orderBy('documents.id');
    }

    /**
     * The refusal of a document for a set of people to a caller outside it, the permission function's own
     * words for a caller it does not ask (CNT-2): the set and the plan or role it names in a field of their
     * own, and the message names that plan or role by its name.
     *
     * @param  PeopleSetChoice  $audience  The set the document is for.
     */
    private function outside(PeopleSetChoice $audience): Refusal
    {
        $words = match ($audience->key) {
            PeopleSetKey::OnPlan => 'members on the plan '.$this->names->shown('planId', (string) $audience->recordId),
            PeopleSetKey::RoleHolders => 'the holders of the role '.$this->names->shown('roleId', (string) $audience->recordId),
            PeopleSetKey::CertificationHolders => 'the holders of the certification '.$this->names->shown('certificationId', (string) $audience->recordId),
            PeopleSetKey::GoodStanding, PeopleSetKey::GoodStandingOrGrace, PeopleSetKey::EventRegistrants, PeopleSetKey::Instructors => $audience->key->words(),
        };

        return new Refusal(RefusalCode::AudienceExcludes, "This is for {$words}.", "The record is for the set {$audience->key->value}, and the caller is not in it.", audience: $audience);
    }
}
