<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Audit;

use App\Contracts\People\PersonRecords;
use App\Contracts\People\PersonRelationships;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\Audit\ListAuditEntriesRequest;
use App\Http\Resources\Audit\AuditEntry;
use App\Http\Resources\Audit\AuditEntryList;
use App\Models\People\Person;
use App\Services\Audit\AuditPath;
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
 * Entries are only ever added: no operation edits or removes one.
 * Everything about one person is asked by `aboutPersonId`: what was done to their record, what they
 * did and what was done for them, under their id and under the id of every record merged into theirs.
 * What a person did (`actorPersonId`), and a person's own history (`recordKind` person with
 * `recordId`), are read under the ids of the records merged into theirs as well (MEM-14, R73).
 *
 * An ordinary field's values are shown to anyone the operation lets in; a sensitive field's kept-apart
 * values only where the field is a person's and the caller may see that field on that person today, by
 * its visibility class ({@see PermittedAuditReading}); a secret field's never. Before and after are
 * always given, null where there is nothing to show. The page's position is sealed into the cursor. An
 * entry made by or for a person whose record was merged since names the person kept, as the people part
 * answers; the entry itself is not changed (R73).
 *
 * A page that shows a person's kept-apart values to a caller who reaches any of them by a role or a key's
 * grant, and not as the person or through a relationship to them that shows that value's class
 * ({@see VisibilityClass::seenThrough()}), is another person's record opened, as readPerson is (AUD-2):
 * one sensitive read is recorded on each such person, in the request's transaction. A payer who also
 * holds a staff role and reads the person's addresses in the trail is recorded, though the payer sees
 * their name by the relationship. Such an entry is of the kind `sensitiveRead`, with the operation `listAuditEntries`, and
 * names the person's record and no field; a change is of the kind `change`.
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
     * @param  PersonRelationships  $relationships  How the caller is related to a person whose values the page shows.
     * @param  AuditPath  $audit  Records the sensitive reads.
     */
    public function __construct(
        private AuditReader $reader,
        private CursorPager $pager,
        private PersonRecords $people,
        private PermissionAnswer $permissions,
        private PersonRelationships $relationships,
        private AuditPath $audit,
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
        $actor = $request->actorPersonId();
        [$recordKind, $recordId] = $request->record();
        $filter = $request->filter(
            $about === null ? [] : $this->people->mergedInto($about),
            $actor === null ? [] : $this->people->mergedInto($actor),
            $recordId !== null && $recordKind === (new Person)->auditRecordKind() ? $this->people->mergedInto($recordId) : [],
        );
        $caller = Caller::of($request);
        $read = $this->reader->read($filter, new PermittedAuditReading($caller, $this->permissions, $this->people), $before, $page->limit);
        if (! $read instanceof AuditPage) {
            return $read;
        }
        $this->recordReadings($caller, $read->shownFor);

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

    /**
     * Record a sensitive read on each person whose kept-apart values the page shows to a caller who
     * reaches any of them by a role or a key's grant (AUD-2): unless every class the page showed of that
     * person is one a relationship of the caller's to them shows, and never on the caller themselves.
     * Once a person, under the person kept where the trail names a record merged since.
     *
     * @param  Caller  $caller  Who read the page.
     * @param  array<string, list<VisibilityClass>>  $shownFor  The people whose values the page shows, as the trail names them, with the classes shown.
     */
    private function recordReadings(Caller $caller, array $shownFor): void
    {
        if ($shownFor === []) {
            return;
        }
        $keptFor = $this->people->keptFor(array_map('strval', array_keys($shownFor)));
        $people = [];
        $classes = [];
        foreach ($shownFor as $personId => $shown) {
            $person = $this->people->find($keptFor[(string) $personId] ?? (string) $personId);
            if ($person === null) {
                continue;
            }
            $people[$person->public_id] = $person;
            foreach ($shown as $class) {
                $classes[$person->public_id][$class->value] = $class;
            }
        }
        foreach ($people as $publicId => $person) {
            $relationships = $caller->personId === null ? [] : $this->relationships->between($caller->personId, $person);
            if (in_array(Relationship::Own, $relationships, true)) {
                continue;
            }
            foreach ($classes[$publicId] ?? [] as $class) {
                if (array_intersect(array_map(static fn (Relationship $through): string => $through->value, $class->seenThrough()), array_map(static fn (Relationship $held): string => $held->value, $relationships)) === []) {
                    $this->audit->recordSensitiveRead($person);

                    break;
                }
            }
        }
    }
}
