<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Audit;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Http\Requests\Audit\ListAuditEntriesRequest;
use App\Http\Resources\Audit\AuditEntry;
use App\Http\Resources\Audit\AuditEntryList;
use App\Services\Audit\AuditReader;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\StandardRefusals;
use App\Support\Audit\AuditEntryView;
use App\Support\Audit\AuditPage;
use App\Support\Refusal;
use App\Support\System\PermittedAuditReading;
use Illuminate\Pagination\Cursor;

/**
 * Search the audit trail (docs/design.md AUD-1 to AUD-7, AUD-9): any record's history field by field,
 * what was done by a person or a key, by time, by kind, by operation and by request, newest first.
 * Everything about one person is asked by `aboutPersonId`: what was done to their record, what they
 * did and what was done for them, under their id and under the id of every record merged into theirs.
 *
 * An ordinary field's values are shown to anyone the operation lets in; a sensitive field's kept-apart
 * values only where the field is a person's and the caller may see that field on that person today, by
 * its visibility class ({@see PermittedAuditReading}); a secret field's never. Before and after are always given, null where there is nothing to
 * show. The page's position is sealed into the cursor. An entry made by or for a person whose record was
 * merged since names the person kept, as the people part answers; the entry itself is not changed (R73).
 */
final readonly class ListAuditEntries
{
    /** The name of the position in a sealed cursor. */
    private const string POSITION = 'before';

    /**
     * @param  AuditReader  $reader  The trail.
     * @param  CursorPager  $pager  Seals and opens the cursor.
     * @param  PersonRecords  $people  The person a merged record's id leads to, and the records merged into a person.
     * @param  PermissionAnswer  $permissions  Which of a person's fields the caller may see.
     */
    public function __construct(
        private AuditReader $reader,
        private CursorPager $pager,
        private PersonRecords $people,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * One page of the entries asked for.
     *
     * @param  ListAuditEntriesRequest  $request  The filters and the page.
     * @return AuditEntryList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     *
     * @throws \RuntimeException When a kept-apart value does not decrypt.
     * @throws \JsonException When an entry's changes are not JSON.
     */
    public function __invoke(ListAuditEntriesRequest $request): AuditEntryList|Refusal
    {
        $page = $request->page();
        $before = null;
        if ($page->cursor !== null) {
            // A cursor another list sealed opens here too; it names no position, and is refused, never thrown.
            $position = $this->pager->open($page->cursor)?->toArray()[self::POSITION] ?? null;
            if (! is_numeric($position)) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
            $before = (int) $position;
        }
        $about = $request->aboutPersonId();
        $filter = $request->filter($about === null ? [] : $this->people->mergedInto($about));
        $read = $this->reader->read($filter, new PermittedAuditReading(Caller::of($request), $this->permissions, $this->people), $before, $page->limit);
        if (! $read instanceof AuditPage) {
            return $read;
        }

        $named = [];
        foreach ($read->entries as $entry) {
            array_push($named, ...array_filter([$entry->actor->personId, $entry->actor->forPersonId], static fn (?string $id): bool => $id !== null));
        }
        $keptFor = $this->people->keptFor(array_values(array_unique($named)));

        return new AuditEntryList(
            array_map(static fn (AuditEntryView $entry): AuditEntry => AuditEntry::of($entry, $keptFor), $read->entries),
            $read->nextBefore === null ? null : $this->pager->seal(new Cursor([self::POSITION => $read->nextBefore])),
        );
    }
}
