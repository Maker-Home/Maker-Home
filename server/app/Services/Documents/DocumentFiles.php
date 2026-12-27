<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Contracts\Documents\DocumentLocks;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Documents\DocumentBodyFormat;
use App\Enums\Files\StoredFileType;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentFile;
use App\Models\Documents\DocumentVersion;
use App\Models\Documents\DocumentVersionFile;
use App\Models\Files\StoredFile;
use App\Services\Files\StoredFiles;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Documents\DocumentFileName;
use App\Support\Files\FilePurpose;
use App\Support\Files\FileRefused;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The files attached to documents (CNT-1, CNT-3, CNT-4, AGR-1): the one place a document's file is put,
 * replaced, listed, given and taken off.
 *
 * Each is kept by the files part for its document, under the purpose {@see PURPOSE}, so it is reached only
 * through the document or one of its versions, and its id is a random one; who may reach the document is the
 * permission function's, asked before any of this. A file is put at a name the admin chooses, under the lock on
 * the document that every change takes, so nothing is added to a document being retired. Putting a file at a
 * name the document has already points the document file at the new stored file and keeps the document file's
 * id, so a body that names it still does. Putting, replacing and removing a file are each a change to the
 * document, so each writes the document's next version, with who made it and the files it then holds. A
 * version keeps its files whole: nothing here removes a stored file but when a version nobody signed is deleted
 * by its own rule and neither the document nor another version holds the file, so the one replaced, and one
 * taken off, stays with every version that held it and is read through that version. A retired document takes
 * no file, and retiring a document deletes every document file it has. The storage plugin is asked to put a
 * file, to open one, and to remove one only as said.
 */
final readonly class DocumentFiles
{
    /** The purpose a document's files are kept for. */
    public const string PURPOSE = 'documentFile';

    /** The largest file a document takes: twenty megabytes. */
    public const int MAX_BYTES = 20_000_000;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  StoredFiles  $files  Keeps and gives the stored files.
     * @param  DocumentVersions  $versions  Writes the version each change of a file makes.
     * @param  DocumentLocks  $locks  The lock every change to a document takes, which asks the caller again.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private StoredFiles $files,
        private DocumentVersions $versions,
        private DocumentLocks $locks,
    ) {}

    /**
     * The purpose of a document's files, as the part declares it: pictures, documents and plain text, none of
     * them encrypted, since what a document shows is no person's.
     */
    public static function purpose(): FilePurpose
    {
        return new FilePurpose(self::PURPOSE, Document::class, [
            StoredFileType::Png, StoredFileType::Jpeg, StoredFileType::Gif, StoredFileType::Webp,
            StoredFileType::Pdf, StoredFileType::Text, StoredFileType::Csv,
        ], self::MAX_BYTES, false);
    }

    /**
     * The largest file a document takes, in bytes: what an operation reads of a body, and no more.
     */
    public function largestBytes(): int
    {
        return $this->files->largestBytes(self::PURPOSE);
    }

    /**
     * Put a file at a name on a document: a new document file, or the one of that name pointed at the new stored
     * file, the one it held staying with the versions that held it; either way the document's next version.
     *
     * @param  Document  $document  The document.
     * @param  DocumentFileName  $name  The name.
     * @param  \SplFileObject  $content  The file, read once from its start.
     * @param  ActedBy  $by  Who puts it: a person, an integration key, or the system.
     * @param  ?Caller  $caller  Who is calling, asked again under the lock; null for the system's own act.
     * @return array{0: DocumentFile, 1: StoredFile}|FileRefused|Refusal The document file and its stored file;
     *                                                                   refused for its type, size or as empty;
     *                                                                   the permission function's refusal where
     *                                                                   the caller may not write the document as
     *                                                                   it now stands; a refusal with code `documentRetired` for
     *                                                                   a retired document, `documentIsLink` for
     *                                                                   a link, which takes no file,
     *                                                                   `invalidArgument` for a new name on a
     *                                                                   document that holds {@see AttachedDocuments::MOST} files, or
     *                                                                   `unavailable` when no storage plugin can
     *                                                                   take it now.
     */
    public function put(Document $document, DocumentFileName $name, \SplFileObject $content, ActedBy $by, ?Caller $caller): array|FileRefused|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($document, $name, $content, $by, $caller): array|FileRefused|Refusal {
            $locked = $this->locks->lockForUpdate($document, $caller, [Permission::MessagesDocumentEdit, Permission::MessagesDocumentMineEdit]);
            if ($locked instanceof Refusal) {
                return $locked;
            }
            if ($locked->retired_at !== null) {
                return self::retired();
            }
            if ($this->versions->current($locked)->body_format === DocumentBodyFormat::Link) {
                return new Refusal(RefusalCode::DocumentIsLink, 'You can\'t add a file to a link.', 'The document is a link, which holds no file.');
            }
            $named = DocumentFile::query()->where('document_id', $locked->id)->where('name', $name->value)->exists();
            if (! $named && DocumentFile::query()->where('document_id', $locked->id)->count() >= AttachedDocuments::MOST) {
                return new Refusal(RefusalCode::InvalidArgument, 'A document can hold at most '.AttachedDocuments::MOST.' files. Remove one before you add another.', 'The document holds '.AttachedDocuments::MOST.' files, the most a document holds; a file at a name it has replaces that one.');
            }
            $kept = $this->files->keep(self::PURPOSE, $locked, $content);
            if (! $kept instanceof StoredFile) {
                return $kept;
            }
            $file = DocumentFile::query()->where('document_id', $locked->id)->where('name', $name->value)->lockForUpdate()->first();
            if ($file === null) {
                $file = new DocumentFile(['document_id' => $locked->id, 'name' => $name->value, 'stored_file_id' => $kept->id]);
                $file->save();
            } else {
                // The stored file it held stays, listed by the versions that held it (CNT-4).
                $file->stored_file_id = $kept->id;
                $file->save();
            }
            $this->versions->next($locked, $by, $this->of($locked));

            return [$file, $kept];
        });
    }

    /**
     * Take one file off a document: its document file is deleted, and its stored file stays with the versions that
     * held it; and the document's next version.
     *
     * @param  Document  $document  The document.
     * @param  DocumentFile  $file  One of its files.
     * @param  ActedBy  $by  Who removes it: a person, an integration key, or the system.
     * @param  ?Caller  $caller  Who is calling, asked again under the lock; null for the system's own act.
     * @return true|Refusal The permission function's refusal where the caller may not write the document as it
     *                      now stands; a refusal with code `documentRetired` for a retired document, whose files
     *                      are gone.
     */
    public function remove(Document $document, DocumentFile $file, ActedBy $by, ?Caller $caller): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($document, $file, $by, $caller): true|Refusal {
            $locked = $this->locks->lockForUpdate($document, $caller, [Permission::MessagesDocumentEdit, Permission::MessagesDocumentMineEdit]);
            if ($locked instanceof Refusal) {
                return $locked;
            }
            if ($locked->retired_at !== null) {
                return self::retired();
            }
            DocumentFile::query()->whereKey($file->id)->where('document_id', $locked->id)->lockForUpdate()->firstOrFail()->delete();
            $this->versions->next($locked, $by, $this->of($locked));

            return true;
        });
    }

    /**
     * Take every file off a document inside the change that retires it, which holds the document's lock: its
     * document files are deleted, and their stored files stay with the versions that held them.
     *
     * @param  Document  $document  The document, locked.
     * @return int How many were taken off.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function removeAllOf(Document $document): int
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A document\'s files are removed inside the change that retires it.');
        }
        $removed = 0;
        foreach (DocumentFile::query()->where('document_id', $document->id)->orderBy('id')->lockForUpdate()->get() as $file) {
            $file->delete();
            $removed++;
        }

        return $removed;
    }

    /**
     * Remove what a version held, inside the transaction that removes the version by its own rule (AGR-1), which
     * holds the document's lock: each file it held, and each stored file among them that neither the document nor
     * another of its versions still holds, so no bytes are left that nothing reaches.
     *
     * @param  Document  $document  The version's document, locked.
     * @param  DocumentVersion  $version  The version, being removed ({@see DocumentVersion::removeUnderRule()}).
     * @return int How many stored files were removed.
     */
    public function removeHeldBy(Document $document, DocumentVersion $version): int
    {
        $stored = [];
        foreach (DocumentVersionFile::query()->where('document_version_id', $version->id)->orderBy('id')->lockForUpdate()->get() as $file) {
            $stored[$file->stored_file_id] = true;
            $file->removeWithVersion($version);
        }
        $removed = 0;
        foreach (StoredFile::query()->whereKey(array_keys($stored))->orderBy('id')->get() as $file) {
            $held = DocumentFile::query()->where('stored_file_id', $file->id)->exists()
                || DocumentVersionFile::query()->where('stored_file_id', $file->id)->exists();
            if (! $held && $this->files->remove(self::PURPOSE, $document, $file->public_id) === true) {
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * A document's files with their stored files, in the order they were first put. The document files are read
     * first and then the stored files, so a file replaced or removed between the two reads, by a change
     * that committed meanwhile, is left out rather than paired with bytes it does not hold; a file put
     * meanwhile is left out too.
     *
     * @param  Document  $document  The document.
     * @return list<array{0: DocumentFile, 1: StoredFile}>
     */
    public function of(Document $document): array
    {
        $documentFiles = DocumentFile::query()->where('document_id', $document->id)->orderBy('id')->get()->all();
        if ($documentFiles === []) {
            return [];
        }
        $stored = [];
        $ids = array_map(static fn (DocumentFile $file): int => $file->stored_file_id, $documentFiles);
        foreach (StoredFile::query()->whereKey($ids)->get() as $file) {
            $stored[$file->id] = $file;
        }
        $listed = [];
        foreach ($documentFiles as $file) {
            if (isset($stored[$file->stored_file_id])) {
                $listed[] = [$file, $stored[$file->stored_file_id]];
            }
        }

        return $listed;
    }

    /**
     * One file of a document, by its id.
     *
     * @param  Document  $document  The document.
     * @param  string  $fileId  The document file's public id, exactly as sent.
     */
    public function find(Document $document, string $fileId): ?DocumentFile
    {
        return DocumentFile::query()->where('document_id', $document->id)->where('public_id', $fileId)->first();
    }

    /**
     * One file of a document as an answer: an attachment, saved under the name it was put at, that must not
     * be stored along the way.
     *
     * @param  Document  $document  The document.
     * @param  DocumentFile  $file  One of its files.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` for a file gone since it was named,
     *                                    or `unavailable` when the plugin that keeps it cannot give it now.
     */
    public function download(Document $document, DocumentFile $file): StoredFileDownload|Refusal
    {
        $stored = StoredFile::query()->whereKey($file->stored_file_id)->first();
        if ($stored === null) {
            return StandardRefusals::notFound();
        }

        return $this->files->download(self::PURPOSE, $document, $stored->public_id, (new DocumentFileName($file->name))->stem());
    }

    /**
     * One file a version of a document held, as an answer (CNT-4): the bytes it held then, saved under the name it
     * was put at, that must not be stored along the way, whatever the document holds now.
     *
     * @param  Document  $document  The document, which the stored file is kept for.
     * @param  DocumentVersionFile  $file  One file of one of its versions.
     * @return StoredFileDownload|Refusal A refusal with code `unavailable` when the plugin that keeps it cannot
     *                                    give it now.
     */
    public function downloadOfVersion(Document $document, DocumentVersionFile $file): StoredFileDownload|Refusal
    {
        $stored = StoredFile::query()->whereKey($file->stored_file_id)->firstOrFail();

        return $this->files->download(self::PURPOSE, $document, $stored->public_id, (new DocumentFileName($file->name))->stem());
    }

    /**
     * The answer to a change of a retired document.
     */
    public static function retired(): Refusal
    {
        return new Refusal(RefusalCode::DocumentRetired, 'This document is deleted, so it is changed no more.', 'The document was retired; it takes no change and no file.');
    }
}
