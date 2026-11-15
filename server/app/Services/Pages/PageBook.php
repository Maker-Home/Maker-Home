<?php

declare(strict_types=1);

namespace App\Services\Pages;

use App\Enums\Catalogue\RefusalCode;
use App\Models\Pages\Page;
use App\Models\Pages\PageVersion;
use App\Models\People\Person;
use App\Support\Api\CursorPager;
use App\Support\Api\Page as ListPage;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Pages\PageChange;
use App\Support\Pages\PageForAudience;
use App\Support\Pages\PageWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * The pages and their versions (docs/design.md CNT-1, CNT-2, CNT-4, CNT-6): the one place a page is made,
 * changed, retired, found and listed. Who may do so is the permission function's; each change is audited.
 * The pages there were before are entered by hand through the same operations, since the system they come
 * from gives no way to read them (CNT-6).
 *
 * A page is made with its first version, so every page has one: the newest is the page as it stands. A
 * change writes a new version holding the whole page as it is after the change, with who made it, and a
 * change that changes nothing writes nothing ({@see PageVersions}). A version is written under a lock on
 * its page, the one its files and its retirement take, so two changes at once are numbered one after the
 * other and neither is lost; a change that names the version it was made from is refused once the page
 * has moved past it, so an admin who edited a page that changed meanwhile is told, and overwrites nothing.
 * An audience names a set of people from the registry of sets ({@see PeopleSets}), with the plan or role
 * the set names, which the set must say can be chosen when it is chosen; a page with no set is for
 * everyone.
 *
 * Retiring a page removes its files and keeps the page and every version of it: it is shown to nobody
 * then but the admins who manage pages, and is changed no more. Where it held files, taking them off is a
 * version of its own. A page retired already is answered as it is.
 */
final readonly class PageBook
{
    /** The most pages one call reads to fill a page of a list kept to what a caller may see. */
    private const int SCAN_LIMIT = 2000;

    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  CursorPager  $pager  Pages the lists.
     * @param  PeopleSets  $sets  The sets an audience may name.
     * @param  PageFiles  $files  Removes a retired page's files, and lists a page's files for a version.
     * @param  PageVersions  $versions  Writes and reads the versions.
     * @param  ClockInterface  $clock  The time a page is retired.
     */
    public function __construct(
        private ConnectionInterface $database,
        private CursorPager $pager,
        private PeopleSets $sets,
        private PageFiles $files,
        private PageVersions $versions,
        private ClockInterface $clock,
    ) {}

    /**
     * Make a page with its first version.
     *
     * @param  PageWriting  $writing  What it says and who it is for.
     * @param  ?Person  $by  The person making it; null for an integration key.
     * @return Page|Refusal A refusal with code `unknownReference` naming `audience` for a set nobody
     *                      answers, or a plan or role that is not on record.
     */
    public function create(PageWriting $writing, ?Person $by): Page|Refusal
    {
        $refused = $this->refusalOfAudience($writing->audience);
        if ($refused !== null) {
            return $refused;
        }

        return $this->database->transaction(function () use ($writing, $by): Page {
            $page = new Page(['retired_at' => null]);
            $page->save();
            $this->versions->write($page, $writing, 1, $by, []);

            return $page;
        });
    }

    /**
     * Change a page: a new version, holding the page as it is after the change, where it changes anything.
     *
     * @param  Page  $page  The page.
     * @param  PageChange  $change  What changes.
     * @param  ?Person  $by  The person changing it; null for an integration key.
     * @return PageVersion|Refusal The version the page stands at after the change; a refusal with code
     *                             `pageRetired` for a retired page, `pageChangedSince` for a change made
     *                             from a version the page has moved past, or `unknownReference` naming
     *                             `audience` as {@see create()} refuses it.
     */
    public function change(Page $page, PageChange $change, ?Person $by): PageVersion|Refusal
    {
        $refused = $change->setsAudience ? $this->refusalOfAudience($change->audience) : null;
        if ($refused !== null) {
            return $refused;
        }

        return $this->database->transaction(function () use ($page, $change, $by): PageVersion|Refusal {
            $locked = PageFiles::lock($page);
            if ($locked->retired_at !== null) {
                return PageFiles::retired();
            }
            $current = $this->versions->current($locked);
            if ($change->fromVersion !== null && $change->fromVersion !== $current->number) {
                return self::changedSince($current->number);
            }
            $now = PageVersions::writingOf($current);
            $after = $change->applyTo($now);
            if ($after->sameAs($now)) {
                return $current;
            }

            return $this->versions->write($locked, $after, $current->number + 1, $by, $this->files->of($locked));
        });
    }

    /**
     * Retire a page: its files are removed, as a version of their own where it held any, and it is shown
     * to nobody but the admins who manage pages. A page retired already is left as it is.
     *
     * @param  Page  $page  The page; it is given the stored values after the change.
     * @param  ?Person  $by  The person retiring it; null for an integration key.
     */
    public function retire(Page $page, ?Person $by): Page
    {
        return $this->database->transaction(function () use ($page, $by): Page {
            $locked = PageFiles::lock($page);
            if ($locked->retired_at === null) {
                if ($this->files->removeAllOf($locked) > 0) {
                    $this->versions->next($locked, $by, []);
                }
                $locked->retired_at = CarbonImmutable::instance($this->clock->now());
                $locked->save();
            }
            $page->setRawAttributes($locked->getAttributes(), true);

            return $page;
        });
    }

    /**
     * A page by its public id, retired or not; null for none.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Page
    {
        return Page::query()->where('public_id', $publicId)->first();
    }

    /**
     * A page as a path names it: the page for a set of people while it is shown to one, and otherwise its
     * plain record (a page for everyone, or a retired page), which no relationship reaches.
     *
     * @param  Page  $page  The page.
     */
    public function inPath(Page $page): Page|PageForAudience
    {
        if ($page->retired_at !== null) {
            return $page;
        }
        $current = $this->versions->current($page);
        $audience = $current->audience();

        return $audience === null ? $page : new PageForAudience($page, $current, $audience);
    }

    /**
     * The version a page stands at: its newest.
     *
     * @param  Page  $page  The page.
     *
     * @throws \LogicException When it has none, which a page made here never lacks.
     */
    public function current(Page $page): PageVersion
    {
        return $this->versions->current($page);
    }

    /**
     * The version each of some pages stands at.
     *
     * @param  list<Page>  $pages  The pages.
     * @return array<int, PageVersion> By the pages' row keys.
     *
     * @throws \LogicException When a page has no version, which a page made here never lacks.
     */
    public function currentOf(array $pages): array
    {
        if ($pages === []) {
            return [];
        }
        $ids = array_map(static fn (Page $page): int => $page->id, $pages);
        $current = [];
        $query = PageVersion::query()->whereIn('page_id', $ids);
        self::newest($query->getQuery());
        foreach ($query->get() as $version) {
            $current[$version->page_id] = $version;
        }
        foreach ($ids as $id) {
            if (! isset($current[$id])) {
                throw new \LogicException('A page is made with its first version.');
            }
        }

        return $current;
    }

    /**
     * One version of a page by its number, or null.
     *
     * @param  Page  $page  The page.
     * @param  int  $number  The number.
     */
    public function findVersion(Page $page, int $number): ?PageVersion
    {
        return PageVersion::query()->where('page_id', $page->id)->where('number', $number)->first();
    }

    /**
     * One page of a page's versions, the first first.
     *
     * @param  Page  $page  The page.
     * @param  PageRequest  $request  The page of the list asked for.
     * @return ListPage<PageVersion>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function versions(Page $page, PageRequest $request): ListPage|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = PageVersion::query()->where('page_id', $page->id)->orderBy('number');

        /** @var ListPage<PageVersion>|Refusal */
        return $this->pager->page($query, $request);
    }

    /**
     * One page of every page, retired ones included, the first made first.
     *
     * @param  PageRequest  $request  The page of the list asked for.
     * @return ListPage<Page>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function all(PageRequest $request): ListPage|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Page::query()->orderBy('id');

        /** @var ListPage<Page>|Refusal */
        return $this->pager->page($query, $request);
    }

    /**
     * One page of the pages for everyone that are shown, the first made first.
     *
     * @param  PageRequest  $request  The page of the list asked for.
     * @return ListPage<Page>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function forEveryone(PageRequest $request): ListPage|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->shownStanding(true)->orderBy('id');

        /** @var ListPage<Page>|Refusal */
        return $this->pager->page($query, $request);
    }

    /**
     * One page of the pages shown to a set of people that a caller may see, the first made first: each
     * page for a set is read, and kept where it is one the caller may see, until the page of the list is
     * full or a call has read as many as it may, when the cursor goes on from the last read.
     *
     * @param  PageRequest  $request  The page of the list asked for.
     * @param  Closure(PageForAudience): bool  $seen  Whether the caller may see a page.
     * @return ListPage<PageForAudience>|Refusal A refusal with code `malformed` for a cursor this list did
     *                                           not give.
     */
    public function forAudiences(PageRequest $request, Closure $seen): ListPage|Refusal
    {
        $cursor = null;
        if ($request->cursor !== null) {
            $cursor = $this->pager->open($request->cursor);
            if ($cursor === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        $query = $this->shownStanding(false)->orderBy('id');
        $kept = [];
        $read = 0;
        while (true) {
            $chunk = min(self::SCAN_LIMIT - $read, max($request->limit, 100));
            try {
                $paginator = (clone $query)->cursorPaginate($chunk, ['*'], 'cursor', $cursor);
            } catch (\UnexpectedValueException) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
            /** @var list<Page> $rows */
            $rows = array_values($paginator->items());
            $read += count($rows);
            $current = $this->currentOf($rows);
            foreach ($rows as $index => $page) {
                $audience = $current[$page->id]->audience();
                if ($audience === null) {
                    continue;
                }
                $named = new PageForAudience($page, $current[$page->id], $audience);
                if (! $seen($named)) {
                    continue;
                }
                $kept[] = $named;
                if (count($kept) === $request->limit) {
                    $last = $index === count($rows) - 1 && ! $paginator->hasMorePages();

                    return new ListPage($kept, $last ? null : $this->pager->seal($this->pager->cursorAfter($paginator, $page)));
                }
            }
            $next = $paginator->hasMorePages() && $rows !== [] ? $this->pager->cursorAfter($paginator, $rows[count($rows) - 1]) : null;
            if ($next === null) {
                return new ListPage($kept, null);
            }
            if ($read >= self::SCAN_LIMIT) {
                return new ListPage($kept, $this->pager->seal($next));
            }
            $cursor = $next;
        }
    }

    /**
     * Whether a page's audience can still be chosen as it stands: for everyone, or a set whose part says
     * the plan or role it names can be chosen now. A page whose audience names a role since retired, or a
     * plan no longer on record, is shown to nobody but the admins who manage pages.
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

        return $this->sets->choosable($audience) ? null : self::unknownAudience('No plan or role in use has that id.');
    }

    /**
     * The refusal of a change made from a version the page has moved past.
     *
     * @param  int  $current  The number of the version the page stands at.
     */
    private static function changedSince(int $current): Refusal
    {
        return new Refusal(RefusalCode::PageChangedSince, 'This page was changed since you opened it. Open it again, then make your change there.', "The change names a version the page has moved past; it stands at version {$current}.", ['fromVersion' => 'The page has moved past this version.']);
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
     * The pages that are shown, for everyone or for a set of people as asked: not retired, and standing
     * at a version that names no set, or that names one.
     *
     * @param  bool  $forEveryone  Whether the pages for everyone are asked, or those for a set.
     * @return Builder<Page>
     */
    private function shownStanding(bool $forEveryone): Builder
    {
        return Page::query()->whereNull('retired_at')->whereExists(static function (QueryBuilder $versions) use ($forEveryone): void {
            $versions->from('page_versions')->whereColumn('page_versions.page_id', 'pages.id');
            self::newest($versions);
            if ($forEveryone) {
                $versions->whereNull('page_versions.audience_set');
            } else {
                $versions->whereNotNull('page_versions.audience_set');
            }
        });
    }

    /**
     * Keep a query of `page_versions` to the newest version of each page it reads: one no later version
     * follows. The query is changed in place.
     *
     * @param  QueryBuilder  $versions  The query.
     */
    private static function newest(QueryBuilder $versions): void
    {
        $versions->whereNotExists(static function (QueryBuilder $later): void {
            $later->from('page_versions as later_versions')
                ->whereColumn('later_versions.page_id', 'page_versions.page_id')
                ->whereColumn('later_versions.number', '>', 'page_versions.number');
        });
    }
}
