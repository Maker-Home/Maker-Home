<?php

declare(strict_types=1);

namespace App\Services\Pages;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Files\StoredFileType;
use App\Models\Files\StoredFile;
use App\Models\Pages\Page;
use App\Models\Pages\PageFile;
use App\Models\People\Person;
use App\Services\Files\StoredFiles;
use App\Support\Api\StandardRefusals;
use App\Support\Files\FilePurpose;
use App\Support\Files\FileRefused;
use App\Support\Files\StoredFileDownload;
use App\Support\Pages\PageFileName;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * The files attached to pages (docs/design.md CNT-1, CNT-3; decision 51 of the plan): the one place a
 * page's file is put, replaced, listed, given and removed. Each is kept by the files part for its page,
 * under the purpose {@see PURPOSE}, so it is never reached but through the page, and its id is a random
 * one. Who may reach the page is the permission function's, asked before any of this.
 *
 * A file is put at a name the admin chooses, under a lock on the page that changing and retiring it take
 * too, so nothing is added to a page being retired. Putting a file at a name the page has already
 * replaces the stored file and keeps the page file's id, so a body that names it still does; the stored
 * file it replaced is removed in the same change. Putting, replacing and removing a file are each a change
 * to the page, so each writes the page's next version, with who made it and the files it then holds
 * ({@see PageVersions}); the bytes of a file replaced or removed are not kept, and the versions that held
 * it say so. A retired page takes no file, and retiring a page removes every file it has, its page files
 * first and then their stored files ({@see removeAllOf()}), since a record that holds a stored file is
 * never deleted.
 */
final readonly class PageFiles
{
    /** The purpose a page's files are kept for. */
    public const string PURPOSE = 'pageFile';

    /** The largest file a page takes: twenty megabytes. */
    public const int MAX_BYTES = 20_000_000;

    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  StoredFiles  $files  Keeps, gives and removes the stored files.
     * @param  PageVersions  $versions  Writes the version each change of a file makes.
     */
    public function __construct(
        private ConnectionInterface $database,
        private StoredFiles $files,
        private PageVersions $versions,
    ) {}

    /**
     * The purpose of a page's files, as the part declares it: pictures, documents and plain text, none of
     * them encrypted, since what a page shows is no person's.
     */
    public static function purpose(): FilePurpose
    {
        return new FilePurpose(self::PURPOSE, Page::class, [
            StoredFileType::Png, StoredFileType::Jpeg, StoredFileType::Gif, StoredFileType::Webp,
            StoredFileType::Pdf, StoredFileType::Text, StoredFileType::Csv,
        ], self::MAX_BYTES, false);
    }

    /**
     * The largest file a page takes, in bytes: what an operation reads of a body, and no more.
     */
    public function largestBytes(): int
    {
        return $this->files->largestBytes(self::PURPOSE);
    }

    /**
     * Put a file at a name on a page: a new page file, or the one of that name with its stored file
     * replaced; either way the page's next version.
     *
     * @param  Page  $page  The page.
     * @param  PageFileName  $name  The name.
     * @param  \SplFileObject  $content  The file, read once from its start.
     * @param  ?Person  $by  The person putting it; null for an integration key.
     * @return array{0: PageFile, 1: StoredFile}|FileRefused|Refusal The page file and its stored file;
     *                                                               refused for its type, size or as empty;
     *                                                               a refusal with code `pageRetired` for
     *                                                               a retired page, or `unavailable` when
     *                                                               no storage plugin can take it now.
     */
    public function put(Page $page, PageFileName $name, \SplFileObject $content, ?Person $by): array|FileRefused|Refusal
    {
        return $this->database->transaction(function () use ($page, $name, $content, $by): array|FileRefused|Refusal {
            $locked = self::lock($page);
            if ($locked->retired_at !== null) {
                return self::retired();
            }
            $kept = $this->files->keep(self::PURPOSE, $locked, $content);
            if (! $kept instanceof StoredFile) {
                return $kept;
            }
            $file = PageFile::query()->where('page_id', $locked->id)->where('name', $name->value)->lockForUpdate()->first();
            if ($file === null) {
                $file = new PageFile(['page_id' => $locked->id, 'name' => $name->value, 'stored_file_id' => $kept->id]);
                $file->save();
            } else {
                $replaced = StoredFile::query()->whereKey($file->stored_file_id)->firstOrFail();
                $file->stored_file_id = $kept->id;
                $file->save();
                $this->files->remove(self::PURPOSE, $locked, $replaced->public_id);
            }
            $this->versions->next($locked, $by, $this->of($locked));

            return [$file, $kept];
        });
    }

    /**
     * Remove one file from a page: the page file, and then its stored file; and the page's next version.
     *
     * @param  Page  $page  The page.
     * @param  PageFile  $file  One of its files.
     * @param  ?Person  $by  The person removing it; null for an integration key.
     * @return true|Refusal A refusal with code `pageRetired` for a retired page, whose files are gone.
     */
    public function remove(Page $page, PageFile $file, ?Person $by): true|Refusal
    {
        return $this->database->transaction(function () use ($page, $file, $by): true|Refusal {
            $locked = self::lock($page);
            if ($locked->retired_at !== null) {
                return self::retired();
            }
            $stored = PageFile::query()->whereKey($file->id)->where('page_id', $locked->id)->lockForUpdate()->firstOrFail();
            $storedFile = StoredFile::query()->whereKey($stored->stored_file_id)->firstOrFail();
            $stored->delete();
            $this->files->remove(self::PURPOSE, $locked, $storedFile->public_id);
            $this->versions->next($locked, $by, $this->of($locked));

            return true;
        });
    }

    /**
     * Remove every file of a page, its page files first and then their stored files, inside the change
     * that retires it, which holds the page's lock.
     *
     * @param  Page  $page  The page, locked.
     * @return int How many were removed.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function removeAllOf(Page $page): int
    {
        if ($this->database->transactionLevel() === 0) {
            throw new \LogicException('A page\'s files are removed inside the change that retires it.');
        }
        foreach (PageFile::query()->where('page_id', $page->id)->orderBy('id')->lockForUpdate()->get() as $file) {
            $file->delete();
        }

        return $this->files->removeAllOf(self::PURPOSE, $page);
    }

    /**
     * A page's files with their stored files, in the order they were first put. The page files are read
     * first and then the stored files, so a file replaced or removed between the two reads, by a change
     * that committed meanwhile, is left out rather than paired with bytes it no longer holds; a file put
     * meanwhile is not yet listed.
     *
     * @param  Page  $page  The page.
     * @return list<array{0: PageFile, 1: StoredFile}>
     */
    public function of(Page $page): array
    {
        $pageFiles = PageFile::query()->where('page_id', $page->id)->orderBy('id')->get()->all();
        if ($pageFiles === []) {
            return [];
        }
        $stored = [];
        foreach ($this->files->of(self::PURPOSE, $page) as $file) {
            $stored[$file->id] = $file;
        }
        $listed = [];
        foreach ($pageFiles as $file) {
            if (isset($stored[$file->stored_file_id])) {
                $listed[] = [$file, $stored[$file->stored_file_id]];
            }
        }

        return $listed;
    }

    /**
     * One file of a page, by its id.
     *
     * @param  Page  $page  The page.
     * @param  string  $fileId  The page file's public id, exactly as sent.
     */
    public function find(Page $page, string $fileId): ?PageFile
    {
        return PageFile::query()->where('page_id', $page->id)->where('public_id', $fileId)->first();
    }

    /**
     * One file of a page as an answer: an attachment, saved under the name it was put at, that must not
     * be stored along the way.
     *
     * @param  Page  $page  The page.
     * @param  PageFile  $file  One of its files.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` for a file gone since it was named,
     *                                    or `unavailable` when the plugin that keeps it cannot give it now.
     */
    public function download(Page $page, PageFile $file): StoredFileDownload|Refusal
    {
        $stored = StoredFile::query()->whereKey($file->stored_file_id)->first();
        if ($stored === null) {
            return StandardRefusals::notFound();
        }

        return $this->files->download(self::PURPOSE, $page, $stored->public_id, (new PageFileName($file->name))->stem());
    }

    /**
     * Take the lock on a page that changing, retiring and its files take, until the transaction ends.
     *
     * @param  Page  $page  The page.
     */
    public static function lock(Page $page): Page
    {
        return Page::query()->whereKey($page->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * The answer to a change of a retired page.
     */
    public static function retired(): Refusal
    {
        return new Refusal(RefusalCode::PageRetired, 'This page is deleted, so it is changed no more.', 'The page was retired; it takes no change and no file.');
    }
}
