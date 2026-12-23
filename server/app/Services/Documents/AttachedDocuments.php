<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Middleware\ResolveInputIds;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationDocument;
use App\Models\Documents\Document;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramDocument;
use App\Support\Api\Caller;
use App\Support\Areas\AreaChain;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The documents a program and a certification carry (CNT-7, PRM-5): the one place each list is written and
 * read.
 *
 * A list is in the order it is shown, at most {@see MOST}, each document once and none retired, sent whole and
 * replacing the record's own; a record starts with none, and one document may go with a program and with a
 * certification. Each row goes through the audit path, as a change of the record it belongs to, and each
 * document named is read again under a shared lock, the one its retirement waits on, so a document a program or
 * a certification carries is never retired. A document that goes with certifications and with no program, need
 * not be signed and is not in the menu is written by those certifications' stewards as well, whoever holds the
 * permission to manage every one of them; which they are is read when the permission function first asks the
 * document, or for a list at once, and never kept. A caller who does not manage documents names on a
 * certification only the documents it carries already and those they write, so choosing a document never gives
 * a steward the power to write it. Until the migration that adds the two tables has run, nothing carries a
 * document and nothing is written.
 */
final readonly class AttachedDocuments
{
    /** The most documents a record carries. */
    public const int MOST = 20;

    /** The field of the input that sends a record's list. */
    public const string FIELD = 'documentIds';

    /**
     * @param  AttachedDocumentsTables  $tables  Whether the tables are there yet.
     * @param  Authorizer  $permissions  Whether a caller manages documents, or writes one.
     * @param  DocumentVersions  $versions  Whether a document is in the menu, and the version each stands at.
     * @param  ReadableDocuments  $readable  Which documents a caller reads by their audience.
     */
    public function __construct(
        private AttachedDocumentsTables $tables,
        private Authorizer $permissions,
        private DocumentVersions $versions,
        private ReadableDocuments $readable,
    ) {}

    /**
     * Check a list sent for a program or a certification, before anything is written: each id names a document
     * not retired; each document the record does not carry already is one the caller reads or writes, so naming
     * one tells nothing of a document they may not read; and on a certification, for a caller who does not manage
     * documents, each document it does not carry already is one they write ({@see DocumentRepository::mayChange()}).
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<string>  $ids  The public ids sent, in order, each once.
     * @param  Program|Certification  $record  The program or the certification the list is for, saved.
     * @return list<Document>|Refusal The documents, in the order sent; a refusal with code `unknownReference`
     *                                naming the field for an id that names no document, a retired one, or one the
     *                                caller neither reads nor writes, each in the same words,
     *                                `permissionMissing` naming the permission to manage documents for one a
     *                                steward reads and may not name, or `unavailable` while the migration is pending.
     */
    public function checked(Caller $caller, array $ids, Program|Certification $record): array|Refusal
    {
        if ($ids !== [] && ! $this->isThere()) {
            return new Refusal(RefusalCode::Unavailable, 'You can\'t choose documents until the update finishes.', 'The migration that adds program_documents and certification_documents is pending.');
        }
        /** @var array<string, Document> $found */
        $found = $ids === [] ? [] : Document::query()->whereIn('public_id', $ids)->whereNull('retired_at')->get()->keyBy('public_id')->all();
        if ($found === []) {
            return $ids === [] ? [] : self::namesNothing(0);
        }
        // What the caller may name is worked out for every document found before the list is walked, so each place
        // is given its one answer in order and the place a refusal names tells nothing of a document further on.
        $carried = array_map(static fn (Document $document): int => $document->id, ($record instanceof Program ? $this->ofPrograms([$record->id]) : $this->ofCertifications([$record->id]))[$record->id] ?? []);
        $added = array_values(array_filter($found, static fn (Document $document): bool => ! in_array($document->id, $carried, true)));
        $managesDocuments = $added === [] || $this->permissions->checkAllRecords($caller, Permission::MessagesDocumentEdit) === true;
        $readable = [];
        $writes = [];
        if (! $managesDocuments) {
            $readable = array_map(static fn (Document $document): int => $document->id, $this->readable->among($caller, $added, $this->versions->currentOf($added)));
            $this->readStewards($added);
            foreach ($added as $document) {
                $writes[$document->id] = $this->permissions->checkRecord($caller, [Permission::MessagesDocumentEdit, Permission::MessagesDocumentMineEdit], $document) === true;
            }
        }
        $documents = [];
        foreach ($ids as $index => $id) {
            $document = $found[$id] ?? null;
            if ($document === null) {
                return self::namesNothing($index);
            }
            if (! $managesDocuments && ! in_array($document->id, $carried, true) && ! $writes[$document->id]) {
                // A document the caller neither reads nor writes is answered as an id that names nothing.
                if (! in_array($document->id, $readable, true)) {
                    return self::namesNothing($index);
                }
                if ($record instanceof Certification) {
                    return new Refusal(
                        RefusalCode::PermissionMissing,
                        'You can\'t add a document you don\'t write. Ask an admin who manages documents to add it.',
                        'Naming a document the certification does not carry asks the permission '.Permission::MessagesDocumentEdit->value.', or that the caller writes the document as a steward of its certifications.',
                        [self::FIELD.".{$index}" => 'Not a document the caller writes.'],
                        permission: Permission::MessagesDocumentEdit,
                    );
                }
            }
            $documents[] = $document;
        }

        return $documents;
    }

    /**
     * The refusal of an id in a list that names no document the caller may name: one not on record, retired, or
     * one they neither read nor write, all in the same words.
     *
     * @param  int  $index  Its place in the list, from 0.
     */
    private static function namesNothing(int $index): Refusal
    {
        return ResolveInputIds::unknown(self::FIELD.".{$index}");
    }

    /**
     * Write a program's list whole, inside the caller's transaction ({@see set()}).
     *
     * @param  Program  $program  The program, saved.
     * @param  list<Document>  $documents  The list, as {@see checked()} answered it.
     * @return ?Refusal What {@see set()} refuses; null for a list written.
     */
    public function setOnProgram(Program $program, array $documents): ?Refusal
    {
        return $this->set(ProgramDocument::class, 'program_id', $program->id, $documents);
    }

    /**
     * Write a certification's list whole, inside the caller's transaction ({@see set()}).
     *
     * @param  Certification  $certification  The certification, saved.
     * @param  list<Document>  $documents  The list, as {@see checked()} answered it.
     * @return ?Refusal What {@see set()} refuses; null for a list written.
     */
    public function setOnCertification(Certification $certification, array $documents): ?Refusal
    {
        return $this->set(CertificationDocument::class, 'certification_id', $certification->id, $documents);
    }

    /**
     * Add a document last to a certification's list, inside the caller's transaction, under a lock on the
     * certification's row, so two added at once take two places and the list never holds more than {@see MOST}.
     *
     * @param  Certification  $certification  The certification, saved.
     * @param  Document  $document  The document, saved, which it does not carry.
     * @return ?Refusal A refusal with code `unknownReference` naming `certificationId` for a certification that
     *                  carries as many as it may, or `unavailable` while the migration is pending; null for a document added.
     */
    public function addLast(Certification $certification, Document $document): ?Refusal
    {
        if (! $this->isThere()) {
            return new Refusal(RefusalCode::Unavailable, 'You can\'t add documents to a certification until the update finishes.', 'The migration that adds certification_documents is pending.');
        }
        Certification::query()->whereKey($certification->id)->lockForUpdate()->first();
        $rows = CertificationDocument::query()->where('certification_id', $certification->id);
        $count = (clone $rows)->count();
        if ($count >= self::MOST) {
            return new Refusal(RefusalCode::UnknownReference, 'A certification carries twenty documents at most.', 'The certification carries '.self::MOST.' documents, the most it may.', ['certificationId' => 'It carries '.self::MOST.' documents already.']);
        }
        $last = $rows->max('position');
        (new CertificationDocument(['certification_id' => $certification->id, 'document_id' => $document->id, 'position' => (is_numeric($last) ? (int) $last : 0) + 1]))->save();

        return null;
    }

    /**
     * Each program's documents, in its order: one statement however many.
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     * @return array<int, list<Document>> By the program's row key; a program that carries none is left out.
     */
    public function ofPrograms(array $programKeys): array
    {
        return $this->of('program_documents', 'program_id', $programKeys);
    }

    /**
     * Each certification's documents, in its order: one statement however many.
     *
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @return array<int, list<Document>> By the certification's row key; a certification that carries none is left out.
     */
    public function ofCertifications(array $certificationKeys): array
    {
        return $this->of('certification_documents', 'certification_id', $certificationKeys);
    }

    /**
     * The programs and the certifications a document goes with, each by name: two statements.
     *
     * @param  Document  $document  The document.
     * @return array{programs: list<Program>, certifications: list<Certification>}
     */
    public function carriersOf(Document $document): array
    {
        if (! $this->isThere()) {
            return ['programs' => [], 'certifications' => []];
        }
        $programs = Program::query()->whereIn('id', ProgramDocument::query()->where('document_id', $document->id)->select('program_id'))->orderBy('name')->orderBy('id')->get()->all();
        $certifications = Certification::query()->whereIn('id', CertificationDocument::query()->where('document_id', $document->id)->select('certification_id'))->orderBy('name')->orderBy('id')->get()->all();

        return ['programs' => array_values($programs), 'certifications' => array_values($certifications)];
    }

    /**
     * Why a document cannot be retired: a program or a certification carries it, the first by name, a program
     * before a certification; null where none does.
     *
     * @param  Document  $document  The document, locked.
     */
    public function refusalToRetire(Document $document): ?Refusal
    {
        $carriers = $this->carriersOf($document);
        $first = $carriers['programs'][0] ?? $carriers['certifications'][0] ?? null;
        if ($first === null) {
            return null;
        }

        return new Refusal(RefusalCode::DocumentInUse, "You can't delete it while {$first->name} carries it. Take it off there first.", 'A program or a certification carries the document, so it is not retired.');
    }

    /**
     * Tell a document how to read the certifications whose stewards write it, when the permission function first
     * asks, unless it knows already. Nothing is read until then.
     *
     * @param  Document  $document  The document.
     */
    public function readLater(Document $document): Document
    {
        return $document->knowsItsStewards() ? $document : $document->readsStewardsBy(fn (Document $asked): array => $this->stewardsOf([$asked])[$asked->id] ?? []);
    }

    /**
     * Tell some documents, a page of a list, to read the certifications whose stewards write each when the
     * permission function first asks any of them, for all of them at once: one statement for the page, and none
     * where nothing asks. A document that knows already is left as it is.
     *
     * @param  list<Document>  $documents  The documents.
     */
    public function readLaterTogether(array $documents): void
    {
        $unread = array_values(array_filter($documents, static fn (Document $document): bool => ! $document->knowsItsStewards()));
        foreach ($unread as $document) {
            $document->readsStewardsBy(function (Document $asked) use ($unread): array {
                $this->readStewards($unread);

                return $asked->stewardCertifications();
            });
        }
    }

    /**
     * Read, for some documents at once, the certifications whose stewards write each: one statement however many.
     *
     * @param  list<Document>  $documents  The documents.
     */
    public function readStewards(array $documents): void
    {
        $stewards = $this->stewardsOf($documents);
        foreach ($documents as $document) {
            $document->stewardedByThese($stewards[$document->id] ?? []);
        }
    }

    /**
     * The certifications whose stewards write each document: every certification it goes with, deleted ones among
     * them, for a document that need not be signed, is not in the menu, is not retired and goes with no program;
     * none for any other. A document a program carries is the admins' alone, so a steward never changes what a
     * program's registrants are handed. Read in four statements however many documents: the certifications with
     * their areas and programs, and the areas above those, so asking whether a caller's limits reach each reads
     * nothing more. Asked again for the document as it is locked, so a program that took it meanwhile counts.
     *
     * @param  list<Document>  $documents  The documents.
     * @return array<int, list<Certification>> By the document's row key; a document none write is left out.
     */
    private function stewardsOf(array $documents): array
    {
        $keys = [];
        foreach ($documents as $document) {
            if (! $document->mustBeSigned() && $document->retired_at === null && ! $this->versions->inMenuOf($document)) {
                $keys[] = $document->id;
            }
        }
        if ($keys === [] || ! $this->isThere()) {
            return [];
        }
        $rows = Certification::query()->join('certification_documents', 'certification_documents.certification_id', '=', 'certifications.id')
            ->whereIn('certification_documents.document_id', $keys)
            ->whereNotExists(static function (QueryBuilder $query): void {
                $query->selectRaw('1')->from('program_documents')->whereColumn('program_documents.document_id', 'certification_documents.document_id');
            })
            ->orderBy('certification_documents.position')
            ->get(['certifications.*', 'certification_documents.document_id as carried_document_id'])->all();
        if ($rows === []) {
            return [];
        }
        (new Certification)->newCollection($rows)->load(['area', 'program', 'refresherProgram']);
        $areas = [];
        foreach ($rows as $certification) {
            if ($certification->area !== null) {
                $areas[$certification->area->id] = $certification->area;
            }
        }
        $above = Area::above(array_values($areas));
        $stewards = [];
        foreach ($rows as $certification) {
            if ($certification->area !== null) {
                $certification->knowChain(AreaChain::of($certification->area, $above));
            }
            $stewards[(int) $certification->getAttribute('carried_document_id')][] = $certification;
        }

        return $stewards;
    }

    /**
     * Each record's documents in its order, from one of the two tables: one statement.
     *
     * @param  string  $table  The table.
     * @param  string  $column  The column of the record a row belongs to.
     * @param  list<int>  $keys  The records' row keys.
     * @return array<int, list<Document>> By the record's row key.
     */
    private function of(string $table, string $column, array $keys): array
    {
        if ($keys === [] || ! $this->isThere()) {
            return [];
        }
        $rows = Document::query()->join($table, "{$table}.document_id", '=', 'documents.id')
            ->whereIn("{$table}.{$column}", array_values(array_unique($keys)))
            ->orderBy("{$table}.{$column}")->orderBy("{$table}.position")
            ->get(['documents.*', "{$table}.{$column} as carried_by"])->all();
        $lists = [];
        foreach ($rows as $document) {
            $lists[(int) $document->getAttribute('carried_by')][] = $document;
        }

        return $lists;
    }

    /**
     * Write a record's list whole: each row kept at its new place, each one not sent removed, and each new one
     * added, every row through the audit path. A row that does not change is not written; a place is checked
     * when the change commits, so rows trade places one by one. Each document named is read again under a shared
     * lock, the one its retirement waits on, so a document retired meanwhile is never carried.
     *
     * @param  class-string<ProgramDocument|CertificationDocument>  $model  The rows' model.
     * @param  string  $column  The column of the record a row belongs to.
     * @param  int  $key  The record's row key.
     * @param  list<Document>  $documents  The list.
     * @return ?Refusal A refusal with code `unknownReference` naming the field for a document retired since it
     *                  was checked; null where the list was written.
     */
    private function set(string $model, string $column, int $key, array $documents): ?Refusal
    {
        if (! $this->isThere()) {
            return null;
        }
        $keys = array_map(static fn (Document $document): int => $document->id, $documents);
        if ($keys !== [] && count(Document::query()->whereKey($keys)->whereNull('retired_at')->orderBy('id')->sharedLock()->pluck('id')->all()) !== count($keys)) {
            return new Refusal(RefusalCode::UnknownReference, 'That names nothing on record that is in use.', self::FIELD.' names a document retired since it was checked.', [self::FIELD => 'A document named was deleted meanwhile.']);
        }
        $wanted = [];
        foreach ($documents as $index => $document) {
            $wanted[$document->id] = $index + 1;
        }
        /** @var list<ProgramDocument|CertificationDocument> $rows */
        $rows = $model::query()->where($column, $key)->orderBy('id')->lockForUpdate()->get()->all();
        foreach ($rows as $row) {
            if (! isset($wanted[$row->document_id])) {
                $row->delete();

                continue;
            }
            $row->position = $wanted[$row->document_id];
            if ($row->isDirty()) {
                $row->save();
            }
            unset($wanted[$row->document_id]);
        }
        foreach ($wanted as $documentKey => $position) {
            /** @var Model $row */
            $row = new $model([$column => $key, 'document_id' => $documentKey, 'position' => $position]);
            $row->save();
        }

        return null;
    }

    /**
     * Whether a program and a certification can carry documents yet: the migration that adds the tables has run.
     */
    public function isThere(): bool
    {
        return $this->tables->isThere();
    }
}
