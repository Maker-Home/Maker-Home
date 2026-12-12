<?php

declare(strict_types=1);

namespace Tests\Support\Search;

use App\Contracts\Authorizer;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Search\SearchFieldType;
use App\Support\Api\Caller;
use App\Support\Audit\ChangedRecord;
use App\Support\Search\MarkedText;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchCondition;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchField;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchResult;
use App\Support\Search\SearchWeight;
use Psr\Clock\ClockInterface;

/**
 * A source of the group Events for the search part's own tests (docs/design.md ADM-13), over events a
 * test writes in memory, read through the permission function for who may see every event. It keeps the
 * rules a real source keeps: an admin who may see every event searches them all, and is shown one that is
 * over as past; any other signed-in person searches only the published events of an audience they are
 * in that are not private and not over, by conditions the words cannot change; and the lines are the final
 * check, read from the event as it is now, so a planted document that says an event is published shows
 * nothing of a draft.
 */
final class EventsTestSource implements SearchSource
{
    /** What a document's audience holds for an event anyone signed in may see. */
    public const string EVERYONE = 'everyone';

    /** @var array<string, array{title: string, published: bool, private: bool, endsAt: int, audience: list<string>}> The events, by id. */
    private array $events = [];

    /**
     * @param  Authorizer  $permissions  The permission function.
     * @param  ClockInterface  $clock  Whether an event is over.
     */
    public function __construct(
        private readonly Authorizer $permissions,
        private readonly ClockInterface $clock,
    ) {}

    /**
     * Write an event as its record would be.
     *
     * @param  string  $id  Its id.
     * @param  string  $title  Its title.
     * @param  bool  $published  Whether it is published; a draft otherwise.
     * @param  bool  $private  Whether it is private.
     * @param  int  $endsAt  When it ends, in seconds since the epoch.
     * @param  list<string>  $audience  The ids of the people it is for; {@see EVERYONE} alone for anyone.
     */
    public function write(string $id, string $title, bool $published = true, bool $private = false, ?int $endsAt = null, array $audience = [self::EVERYONE]): void
    {
        $this->events[$id] = ['title' => $title, 'published' => $published, 'private' => $private, 'endsAt' => $endsAt ?? $this->clock->now()->getTimestamp() + 86400, 'audience' => $audience];
    }

    /**
     * Events.
     */
    #[\Override]
    public function group(): SearchGroup
    {
        return SearchGroup::Events;
    }

    /**
     * The permissions its group asks, by whose area a personal token its person narrowed is asked the group at
     * all (API-18).
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsEventView];
    }

    /**
     * The title, searched, and the facts to hold an ask to.
     */
    #[\Override]
    public function collection(): SearchCollection
    {
        return new SearchCollection('testEvents', [
            SearchField::searchedText('title'),
            SearchField::condition('published', SearchFieldType::Boolean),
            SearchField::condition('private', SearchFieldType::Boolean),
            SearchField::condition('endsAt', SearchFieldType::Integer),
            SearchField::condition('audience', SearchFieldType::TextList),
        ]);
    }

    /**
     * No type of record: its events are in memory.
     *
     * @return list<string>
     */
    #[\Override]
    public function watches(): array
    {
        return [];
    }

    /**
     * None.
     *
     * @param  ChangedRecord  $record  The record.
     * @return list<string>
     */
    #[\Override]
    public function listFedBy(ChangedRecord $record): array
    {
        return [];
    }

    /**
     * Every event, in the byte order of the ids.
     *
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function listIds(?string $after, int $limit): array
    {
        $ids = array_map(strval(...), array_keys($this->events));
        usort($ids, strcmp(...));

        return array_slice(array_values(array_filter($ids, static fn (string $id): bool => $after === null || strcmp($id, $after) > 0)), 0, $limit);
    }

    /**
     * Each event as it is.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<SearchDocument>
     */
    #[\Override]
    public function getDocuments(array $ids): array
    {
        $documents = [];
        foreach ($ids as $id) {
            if (isset($this->events[$id])) {
                $documents[] = new SearchDocument($id, $this->events[$id]);
            }
        }

        return $documents;
    }

    /**
     * Every event for an admin who may see every one; the published events of the caller's audience that
     * are not private and not over for anyone else signed in; nothing for a caller with no person.
     *
     * @param  Caller  $caller  Who asked.
     * @param  string  $words  The words.
     * @param  int  $limit  The most to ask for.
     * @param  int  $offset  The place to start from.
     */
    #[\Override]
    public function getQuery(Caller $caller, string $words, int $limit, int $offset): ?SearchQuery
    {
        if ($this->seesAll($caller)) {
            return new SearchQuery($this->collection(), $words, [new SearchWeight('title')], [], $limit, $offset);
        }
        if ($caller->personId === null) {
            return null;
        }

        return new SearchQuery($this->collection(), $words, [new SearchWeight('title')], [
            SearchCondition::equals('published', true),
            SearchCondition::equals('private', false),
            SearchCondition::above('endsAt', $this->clock->now()->getTimestamp()),
            SearchCondition::oneOf('audience', [self::EVERYONE, $caller->personId->value]),
        ], $limit, $offset);
    }

    /**
     * A line for each event the caller may see as it is now: an over event is past.
     *
     * @param  Caller  $caller  Who asked.
     * @param  list<SearchHit>  $hits  The hits.
     * @return list<SearchResult>
     */
    #[\Override]
    public function listLines(Caller $caller, array $hits): array
    {
        $all = $this->seesAll($caller);
        $now = $this->clock->now()->getTimestamp();
        $lines = [];
        foreach ($hits as $hit) {
            $event = $this->events[$hit->id] ?? null;
            if ($event === null) {
                continue;
            }
            $over = $event['endsAt'] <= $now;
            $seen = $all || ($caller->personId !== null && $event['published'] && ! $event['private'] && ! $over
                && (in_array(self::EVERYONE, $event['audience'], true) || in_array($caller->personId->value, $event['audience'], true)));
            if ($seen) {
                $lines[] = new SearchResult($hit->id, MarkedText::marking($event['title'], $hit->matched['title'] ?? []), null, $over);
            }
        }

        return $lines;
    }

    /**
     * Whether the caller may see every event.
     *
     * @param  Caller  $caller  Who asked.
     */
    private function seesAll(Caller $caller): bool
    {
        return $this->permissions->checkAllRecords($caller, Permission::EventsEventView) === true;
    }
}
