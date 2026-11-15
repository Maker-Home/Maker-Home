<?php

declare(strict_types=1);

namespace App\Services\Pages;

use App\Http\Resources\Pages\ManagedPageHeading;
use App\Http\Resources\Pages\PageAudience;
use App\Http\Resources\Pages\PageContent;
use App\Http\Resources\Pages\PageFile;
use App\Http\Resources\Pages\PageHeading;
use App\Http\Resources\Pages\PageVersion;
use App\Http\Resources\Pages\PageVersionFile;
use App\Models\Pages\Page;
use App\Models\Pages\PageVersion as PageVersionRecord;
use App\Models\Pages\PageVersionFile as PageVersionFileRecord;
use App\Models\People\Person;
use App\Support\PublicId;

/**
 * The answers of the pages tag (docs/design.md CNT-1, CNT-4), built in one place from the records.
 */
final readonly class PageAnswers
{
    /**
     * @param  PageBook  $book  The pages and their versions.
     * @param  PageFiles  $files  The pages' files.
     * @param  PageVersions  $versions  The files each version held.
     */
    public function __construct(
        private PageBook $book,
        private PageFiles $files,
        private PageVersions $versions,
    ) {}

    /**
     * A page as it stands, with its files.
     *
     * @param  Page  $page  The page.
     * @param  ?PageVersionRecord  $current  The version it stands at, where the caller has it.
     */
    public function content(Page $page, ?PageVersionRecord $current = null): PageContent
    {
        $current ??= $this->book->current($page);
        $files = [];
        foreach ($this->files->of($page) as [$file, $stored]) {
            $files[] = PageFile::of($file, $stored);
        }

        return new PageContent($page->publicId(), $current->title, $current->body, PageAudience::of($current->audience()), $current->number, $current->created_at, $page->retired_at, $files);
    }

    /**
     * Pages in a list.
     *
     * @param  list<Page>  $pages  The pages.
     * @return list<PageHeading>
     */
    public function headings(array $pages): array
    {
        $current = $this->book->currentOf($pages);

        return array_map(static fn (Page $page): PageHeading => new PageHeading(
            $page->publicId(),
            $current[$page->id]->title,
            PageAudience::of($current[$page->id]->audience()),
            $current[$page->id]->number,
            $current[$page->id]->created_at,
            $page->retired_at,
        ), $pages);
    }

    /**
     * Pages in the list of every page, each saying whether its audience can still be chosen, which is
     * asked once for each audience among them.
     *
     * @param  list<Page>  $pages  The pages.
     * @return list<ManagedPageHeading>
     */
    public function managedHeadings(array $pages): array
    {
        $current = $this->book->currentOf($pages);
        $inUse = [];
        foreach ($current as $version) {
            $audience = $version->audience();
            $inUse[$version->audience_set.'/'.$version->audience_record] ??= $this->book->audienceInUse($audience);
        }

        return array_map(static fn (Page $page): ManagedPageHeading => new ManagedPageHeading(
            $page->publicId(),
            $current[$page->id]->title,
            PageAudience::of($current[$page->id]->audience()),
            $inUse[$current[$page->id]->audience_set.'/'.$current[$page->id]->audience_record],
            $current[$page->id]->number,
            $current[$page->id]->created_at,
            $page->retired_at,
        ), $pages);
    }

    /**
     * Versions of one page, each with the files it held: a file's bytes are kept only where the page as
     * it stands holds the same bytes under the same id.
     *
     * @param  Page  $page  Their page.
     * @param  list<PageVersionRecord>  $versions  The versions.
     * @return list<PageVersion>
     */
    public function versions(Page $page, array $versions): array
    {
        $makers = array_values(array_unique(array_filter(array_map(static fn (PageVersionRecord $version): ?int => $version->made_by_person_id, $versions), static fn (?int $key): bool => $key !== null)));
        /** @var array<int, string> $ids */
        $ids = $makers === [] ? [] : Person::query()->whereKey($makers)->pluck('public_id', 'id')->all();
        $held = $this->versions->filesOf($versions);
        $kept = [];
        foreach ($this->files->of($page) as [$file, $stored]) {
            $kept[$file->public_id] = $stored->public_id;
        }

        return array_map(static function (PageVersionRecord $version) use ($page, $ids, $held, $kept): PageVersion {
            $maker = $version->made_by_person_id === null ? null : ($ids[$version->made_by_person_id] ?? null);
            $files = array_map(static fn (PageVersionFileRecord $file): PageVersionFile => new PageVersionFile(
                self::publicId($file->page_file),
                $file->name,
                $file->file_type,
                $file->size_bytes,
                ($kept[$file->page_file] ?? null) === $file->stored_file,
            ), $held[$version->id] ?? []);

            return new PageVersion(
                $page->publicId(),
                $version->number,
                $version->title,
                $version->body,
                PageAudience::of($version->audience()),
                $files,
                $maker === null ? null : self::publicId($maker),
                $version->created_at,
            );
        }, $versions);
    }

    /**
     * A stored public id as a value.
     *
     * @param  string  $text  The id as stored.
     *
     * @throws \LogicException When it is not one, which no id stored here is.
     */
    private static function publicId(string $text): PublicId
    {
        $id = PublicId::fromText($text);

        return $id instanceof PublicId ? $id : throw new \LogicException('A stored id is a public id.');
    }
}
