<?php

declare(strict_types=1);

namespace App\Services\Pages;

use App\Models\Files\StoredFile;
use App\Models\Pages\Page;
use App\Models\Pages\PageFile;
use App\Models\Pages\PageVersion;
use App\Models\Pages\PageVersionFile;
use App\Models\People\Person;
use App\Support\Pages\PageWriting;

/**
 * The numbered versions of a page (docs/design.md CNT-4): the one place a version is written and the
 * files it held are read. Every change to a page is a version, with who made it: a change to its words or
 * its audience, and a file put on it, replaced or taken off, each write one holding the whole page as it
 * is after the change, its files included by name, type and size. The bytes of a file are kept only while
 * the page as it stands holds them, so a version that lists a file since replaced or removed says that
 * its bytes are not kept. A version is written by the page's own writers, {@see PageBook} and
 * {@see PageFiles}, under the lock on its page that each takes, so two changes at once are numbered one
 * after the other and neither is lost.
 */
final readonly class PageVersions
{
    /**
     * The version a page stands at: its newest.
     *
     * @param  Page  $page  The page.
     *
     * @throws \LogicException When it has none, which a page made here never lacks.
     */
    public function current(Page $page): PageVersion
    {
        return PageVersion::query()->where('page_id', $page->id)->orderByDesc('number')->first()
            ?? throw new \LogicException('A page is made with its first version.');
    }

    /**
     * Write the version after a page's newest, saying what that one says, for a change to the page's
     * files alone.
     *
     * @param  Page  $page  The page, locked in this transaction.
     * @param  ?Person  $by  The person making the change; null for an integration key.
     * @param  list<array{0: PageFile, 1: StoredFile}>  $files  The files the page holds after the change.
     */
    public function next(Page $page, ?Person $by, array $files): PageVersion
    {
        $current = $this->current($page);

        return $this->write($page, self::writingOf($current), $current->number + 1, $by, $files);
    }

    /**
     * Write a version of a page, with the files it holds.
     *
     * @param  Page  $page  The page, locked or new in this transaction.
     * @param  PageWriting  $writing  What it says and who it is for.
     * @param  int  $number  Its number.
     * @param  ?Person  $by  The person making it; null for an integration key.
     * @param  list<array{0: PageFile, 1: StoredFile}>  $files  The files the page holds as the version stands.
     */
    public function write(Page $page, PageWriting $writing, int $number, ?Person $by, array $files): PageVersion
    {
        $version = new PageVersion([
            'page_id' => $page->id,
            'number' => $number,
            'title' => $writing->title,
            'body' => $writing->body,
            'audience_set' => $writing->audience?->key->value,
            'audience_record' => $writing->audience?->recordId,
            'made_by_person_id' => $by?->id,
        ]);
        $version->save();
        foreach ($files as [$file, $stored]) {
            (new PageVersionFile([
                'page_version_id' => $version->id,
                'page_file' => $file->public_id,
                'name' => $file->name,
                'file_type' => $stored->file_type,
                'size_bytes' => $stored->size_bytes,
                'stored_file' => $stored->public_id,
            ]))->save();
        }

        return $version;
    }

    /**
     * The files each of some versions held, each version's in the order they were first put.
     *
     * @param  list<PageVersion>  $versions  The versions.
     * @return array<int, list<PageVersionFile>> By the versions' row keys; a version that held none has none.
     */
    public function filesOf(array $versions): array
    {
        $held = [];
        foreach ($versions as $version) {
            $held[$version->id] = [];
        }
        if ($held === []) {
            return [];
        }
        foreach (PageVersionFile::query()->whereIn('page_version_id', array_keys($held))->orderBy('id')->get() as $file) {
            $held[$file->page_version_id][] = $file;
        }

        return $held;
    }

    /**
     * What a version says and who it is for.
     *
     * @param  PageVersion  $version  The version.
     */
    public static function writingOf(PageVersion $version): PageWriting
    {
        return new PageWriting($version->title, $version->body, $version->audience());
    }
}
