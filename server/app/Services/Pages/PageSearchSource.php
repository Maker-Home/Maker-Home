<?php

declare(strict_types=1);

namespace App\Services\Pages;

use App\Contracts\Capabilities\SearchAsk;
use App\Contracts\Capabilities\SearchCollection;
use App\Contracts\Capabilities\SearchCondition;
use App\Contracts\Capabilities\SearchDocument;
use App\Contracts\Capabilities\SearchField;
use App\Contracts\Capabilities\SearchHit;
use App\Contracts\Capabilities\SearchWeight;
use App\Contracts\PermissionAnswer;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Integrations\SearchFieldType;
use App\Models\Pages\Page;
use App\Models\Pages\PageVersion;
use App\Support\Api\Caller;
use App\Support\Audit\ChangedRecord;
use App\Support\Pages\PageForAudience;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Search\MarkedText;
use App\Support\Search\SearchLine;

/**
 * Pages, for search (docs/design.md ADM-13, ADM-14, CNT-1, CNT-2): found by the title and the text of the
 * version each stands at. A document holds those two, whether the page is retired and the set of people
 * it is shown to, recorded facts all, and never a file.
 *
 * An admin who may see every page asks for every page, a retired one among them, which is past. Anyone
 * else signed in asks only for the pages that are not retired and are shown to everyone or to a set the
 * permission function says they are in, asked once for each set as the list of their pages asks, by
 * conditions the words cannot change. Each line is read from the page as it stands now and asked again of
 * the permission function in the same way, so a page retired or given another set since shows nothing.
 */
final readonly class PageSearchSource implements SearchSource
{
    /** What a document's audience holds for a page shown to everyone. */
    public const string EVERYONE = 'everyone';

    /**
     * @param  PageVersions  $versions  The version each page stands at.
     * @param  PermissionAnswer  $permissions  Who may see every page, and who is in a page's set of people.
     */
    public function __construct(
        private PageVersions $versions,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Pages.
     */
    #[\Override]
    public function group(): SearchGroup
    {
        return SearchGroup::Pages;
    }

    /**
     * The title and the text, searched, and whether it is retired and whom it is shown to, to hold an ask to.
     */
    #[\Override]
    public function collection(): SearchCollection
    {
        return new SearchCollection('pages', [
            SearchField::searchedText('title'),
            SearchField::searchedText('body'),
            SearchField::condition('retired', SearchFieldType::Boolean),
            SearchField::condition('audience', SearchFieldType::Text),
        ]);
    }

    /**
     * A page, and its versions, the newest of which a document copies.
     *
     * @return list<string>
     */
    #[\Override]
    public function watches(): array
    {
        return [(new Page)->auditRecordKind(), (new PageVersion)->auditRecordKind()];
    }

    /**
     * The page itself, or the page of a version.
     *
     * @param  ChangedRecord  $record  A page or a version.
     * @return list<string>
     */
    #[\Override]
    public function fedBy(ChangedRecord $record): array
    {
        if ($record->kind === (new Page)->auditRecordKind()) {
            return [$record->publicId];
        }

        return array_values(array_map(strval(...), Page::query()->whereIn('id', PageVersion::query()->where('public_id', $record->publicId)->select('page_id'))->pluck('public_id')->all()));
    }

    /**
     * Every page, retired ones among them, in the byte order of the ids.
     *
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function ids(?string $after, int $limit): array
    {
        $query = Page::query()->orderByRaw('public_id collate "C"')->limit($limit);
        if ($after !== null) {
            $query->whereRaw('public_id collate "C" > ?', [$after]);
        }

        return array_values(array_map(strval(...), $query->pluck('public_id')->all()));
    }

    /**
     * Each page's title and text as the version it stands at gives them, whether it is retired, and whom
     * it is shown to.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<SearchDocument>
     */
    #[\Override]
    public function documents(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $pages = array_values(Page::query()->whereIn('public_id', $ids)->orderBy('id')->get()->all());
        $current = $this->versions->currentOf($pages);
        $documents = [];
        foreach ($pages as $page) {
            $version = $current[$page->id];
            $documents[] = new SearchDocument($page->public_id, [
                'title' => $version->title,
                'body' => $version->body,
                'retired' => $page->retired_at !== null,
                'audience' => self::audienceKey($version->audience()),
            ]);
        }

        return $documents;
    }

    /**
     * Every page for an admin who may see every page; for anyone else signed in, the pages not retired
     * that are shown to everyone or to a set they are in.
     *
     * @param  Caller  $caller  Who asked.
     * @param  string  $words  The words.
     * @param  int  $limit  The most to ask for.
     * @param  int  $offset  The place to start from.
     */
    #[\Override]
    public function ask(Caller $caller, string $words, int $limit, int $offset): ?SearchAsk
    {
        $weights = [new SearchWeight('title', 2), new SearchWeight('body')];
        if ($this->seesAll($caller)) {
            return new SearchAsk($this->collection(), $words, $weights, [], $limit, $offset);
        }
        if ($caller->personId === null) {
            return null;
        }
        $audiences = [self::EVERYONE];
        foreach ($this->versions->oneForEachAudience() as $named) {
            if ($this->permissions->forRecord($caller, Permission::MessagesPageRead, $named) === true) {
                $audiences[] = self::audienceKey($named->audience);
            }
        }

        return new SearchAsk($this->collection(), $words, $weights, [
            SearchCondition::equals('retired', false),
            SearchCondition::oneOf('audience', $audiences),
        ], $limit, $offset);
    }

    /**
     * A line for each page found that the caller may see as it stands now, by its title: past where it is
     * retired, which only an admin who may see every page is shown.
     *
     * @param  Caller  $caller  Who asked.
     * @param  list<SearchHit>  $hits  The hits.
     * @return list<SearchLine>
     */
    #[\Override]
    public function lines(Caller $caller, array $hits): array
    {
        if ($hits === []) {
            return [];
        }
        $all = $this->seesAll($caller);
        if (! $all && $caller->personId === null) {
            return [];
        }
        $pages = Page::query()->whereIn('public_id', array_map(static fn (SearchHit $hit): string => $hit->id, $hits))->get()->keyBy('public_id');
        $current = $this->versions->currentOf(array_values($pages->all()));
        /** @var array<string, bool> $reached Whether the caller is in each set, by its key. */
        $reached = [];
        $lines = [];
        foreach ($hits as $hit) {
            $page = $pages->get($hit->id);
            if (! $page instanceof Page) {
                continue;
            }
            $version = $current[$page->id];
            $retired = $page->retired_at !== null;
            $audience = $version->audience();
            $seen = $all || (! $retired && ($audience === null
                || ($reached[self::audienceKey($audience)] ??= $this->permissions->forRecord($caller, Permission::MessagesPageRead, new PageForAudience($page, $version, $audience)) === true)));
            if ($seen) {
                $lines[] = new SearchLine($hit->id, MarkedText::marking($version->title, $hit->matched['title'] ?? []), null, $retired);
            }
        }

        return $lines;
    }

    /**
     * Whether the caller may see every page.
     *
     * @param  Caller  $caller  Who asked.
     */
    private function seesAll(Caller $caller): bool
    {
        return $this->permissions->holdsForEveryRecord($caller, Permission::MessagesPageViewAll) === true;
    }

    /**
     * What a document's audience holds for a set of people: {@see EVERYONE} for none, and otherwise the
     * set's key and the record it names.
     *
     * @param  ?PeopleSetChoice  $audience  The set; null for everyone.
     */
    private static function audienceKey(?PeopleSetChoice $audience): string
    {
        return $audience === null ? self::EVERYONE : $audience->key->value.'/'.($audience->recordId ?? '');
    }
}
