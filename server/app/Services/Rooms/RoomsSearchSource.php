<?php

declare(strict_types=1);

namespace App\Services\Rooms;

use App\Contracts\Capabilities\SearchAsk;
use App\Contracts\Capabilities\SearchCollection;
use App\Contracts\Capabilities\SearchDocument;
use App\Contracts\Capabilities\SearchField;
use App\Contracts\Capabilities\SearchHit;
use App\Contracts\Capabilities\SearchWeight;
use App\Contracts\PermissionAnswer;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Models\Rooms\Room;
use App\Support\Api\Caller;
use App\Support\Audit\ChangedRecord;
use App\Support\Search\MarkedText;
use App\Support\Search\SearchLine;

/**
 * What the rooms part offers search (docs/design.md ADM-13, D212): the group Rooms, found by an admin who
 * may see the rooms. A document holds a room's name, and nothing else. The lines are the final check: each
 * room is read again as a room's own read gives it, and one retired is past, drawn greyed and last.
 */
final readonly class RoomsSearchSource implements SearchSource
{
    /** The collection's name at the engine. */
    public const string COLLECTION = 'rooms';

    /**
     * @param  PermissionAnswer  $permissions  Who may see the rooms.
     */
    public function __construct(private PermissionAnswer $permissions) {}

    /**
     * Rooms.
     */
    #[\Override]
    public function group(): SearchGroup
    {
        return SearchGroup::Rooms;
    }

    /**
     * The name, searched.
     */
    #[\Override]
    public function collection(): SearchCollection
    {
        return new SearchCollection(self::COLLECTION, [SearchField::searchedText('name')]);
    }

    /**
     * A room.
     *
     * @return list<string>
     */
    #[\Override]
    public function watches(): array
    {
        return [(new Room)->auditRecordKind()];
    }

    /**
     * The room itself.
     *
     * @param  ChangedRecord  $record  The record.
     * @return list<string>
     */
    #[\Override]
    public function fedBy(ChangedRecord $record): array
    {
        return [$record->publicId];
    }

    /**
     * Every room, retired ones among them, in the byte order of their ids.
     *
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function ids(?string $after, int $limit): array
    {
        $query = Room::query()->orderByRaw('public_id collate "C"')->limit($limit);
        if ($after !== null) {
            $query->whereRaw('public_id collate "C" > ?', [$after]);
        }

        return array_values(array_map(strval(...), $query->pluck('public_id')->all()));
    }

    /**
     * Each room by its name.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<SearchDocument>
     */
    #[\Override]
    public function documents(array $ids): array
    {
        return array_map(static fn (Room $room): SearchDocument => new SearchDocument($room->public_id, ['name' => $room->name]), $this->rooms($ids));
    }

    /**
     * The name, for a caller who may see the rooms; null for anyone else.
     *
     * @param  Caller  $caller  Who asked.
     * @param  string  $words  The words.
     * @param  int  $limit  The most to ask for.
     * @param  int  $offset  The place to start from.
     */
    #[\Override]
    public function ask(Caller $caller, string $words, int $limit, int $offset): ?SearchAsk
    {
        if (! $this->seesRooms($caller)) {
            return null;
        }

        return new SearchAsk($this->collection(), $words, [new SearchWeight('name')], [], $limit, $offset);
    }

    /**
     * A line for each room found, by its name: one retired is past.
     *
     * @param  Caller  $caller  Who asked.
     * @param  list<SearchHit>  $hits  The hits.
     * @return list<SearchLine>
     */
    #[\Override]
    public function lines(Caller $caller, array $hits): array
    {
        if ($hits === [] || ! $this->seesRooms($caller)) {
            return [];
        }
        $rooms = [];
        foreach ($this->rooms(array_map(static fn (SearchHit $hit): string => $hit->id, $hits)) as $room) {
            $rooms[$room->public_id] = $room;
        }
        $lines = [];
        foreach ($hits as $hit) {
            $room = $rooms[$hit->id] ?? null;
            if ($room !== null) {
                $lines[] = new SearchLine($hit->id, MarkedText::marking($room->name, $hit->matched['name'] ?? []), $room->retired_at === null ? null : new MarkedText('Retired'), $room->retired_at !== null);
            }
        }

        return $lines;
    }

    /**
     * Whether the caller may see the rooms.
     *
     * @param  Caller  $caller  Who asked.
     */
    private function seesRooms(Caller $caller): bool
    {
        return $this->permissions->holdsForEveryRecord($caller, Permission::EventsRoomView) === true;
    }

    /**
     * The rooms of some ids, in one read.
     *
     * @param  list<string>  $ids  The public ids.
     * @return list<Room>
     */
    private function rooms(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(Room::query()->whereIn('public_id', $ids)->orderBy('id')->get()->all());
    }
}
