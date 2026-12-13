<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Audit;

use App\Contracts\Authorizer;
use App\Contracts\People\PersonRepository;
use App\Http\Requests\Audit\ListAuditEntriesRequest;
use App\Http\Resources\Audit\AuditEntry;
use App\Http\Resources\Audit\AuditEntryList;
use App\Models\People\Person;
use App\Services\Audit\AuditReader;
use App\Services\Audit\AuditRecordNames;
use App\Services\Lists\DayRanges;
use App\Services\SignIn\PersonalTokenService;
use App\Support\Api\Caller;
use App\Support\Audit\AuditEntryView;
use App\Support\Audit\AuditPage;
use App\Support\Refusal;
use App\Support\System\PermittedAuditReading;

/**
 * Search the audit trail (docs/design.md AUD-1 to AUD-7, AUD-9): any record's history field by field,
 * what was done by a person or a key, by time, by type, by operation and by request, newest first.
 * Entries are only ever added: no operation edits or removes one.
 * Everything about one person is asked by `aboutPersonId`: what was done to their record, what they
 * did and what was done for them, under their id and under the id of every record merged into theirs.
 * What a person did (`actorPersonId`), and a person's own history (`recordType` person with
 * `recordId`), are read under the ids of the records merged into theirs as well (MEM-14, R73).
 *
 * An entry made with a personal token names the token, by its id and the name its person gave it, a
 * token revoked or ended since as well, and `personalTokenId` lists what one token did (API-18).
 *
 * Beside each id of a person who acted or was acted for, of a key that acted, and of the record, an entry
 * gives the name, read from the records as they stand when the trail is read, once for the page for each
 * type of record: a person's display name, a key's name, and a record's name where its type has one, as a
 * reference names it (API-4). A record that is gone, or whose type has no name, is named by its id alone.
 *
 * An ordinary field's values are shown to anyone the operation lets in; a sensitive field's kept-apart
 * values only where the field is a person's and the caller may see that field on that person today, by
 * its visibility class ({@see PermittedAuditReading}); a secret field's never. Before and after are
 * always given, null where there is nothing to show. The trail is paged by the shared pager. An
 * entry made by or for a person whose record was merged since names the person kept, as the people part
 * answers; the entry itself is not changed (R73).
 */
final readonly class ListAuditEntries
{
    /**
     * @param  AuditReader  $reader  The trail.
     * @param  PersonRepository  $people  The person a merged record's id leads to, and the records merged into a person.
     * @param  Authorizer  $permissions  Which of a person's fields the caller may see.
     * @param  DayRanges  $ranges  Resolves a preset of days.
     * @param  PersonalTokenService  $tokens  The names of the personal tokens entries were made with.
     * @param  AuditRecordNames  $names  The names of the people, keys and records entries name.
     */
    public function __construct(
        private AuditReader $reader,
        private PersonRepository $people,
        private Authorizer $permissions,
        private DayRanges $ranges,
        private PersonalTokenService $tokens,
        private AuditRecordNames $names,
    ) {}

    /**
     * One page of the entries asked for.
     *
     * @param  ListAuditEntriesRequest  $request  The filters and the page.
     * @return AuditEntryList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     *
     * @throws \RuntimeException When a kept-apart value does not decrypt.
     * @throws \JsonException When an entry's changes are not JSON.
     */
    public function __invoke(ListAuditEntriesRequest $request): AuditEntryList|Refusal
    {
        $page = $request->page();
        $about = $request->aboutPersonId();
        $actor = $request->actorPersonId();
        [$recordType, $recordId] = $request->record();
        $filter = $request->filter(
            $this->ranges,
            $about === null ? [] : $this->people->getMergedIds($about),
            $actor === null ? [] : $this->people->getMergedIds($actor),
            $recordId !== null && $recordType === (new Person)->getAuditRecordType() ? $this->people->getMergedIds($recordId) : [],
        );
        $caller = Caller::of($request);
        $read = $this->reader->read($filter, new PermittedAuditReading($caller, $this->permissions, $this->people), $page);
        if (! $read instanceof AuditPage) {
            return $read;
        }

        $named = [];
        foreach ($read->entries as $entry) {
            array_push($named, ...array_filter([$entry->actor->personId, $entry->actor->forPersonId], static fn (?string $id): bool => $id !== null));
        }
        $keptFor = $this->people->resolveMergedIds(array_values(array_unique($named)));
        $tokenNames = $this->tokens->names(AuditEntry::personalTokenIds($read->entries));
        $names = $this->names->of(AuditEntry::namedIds($read->entries, $keptFor));

        $items = array_map(static fn (AuditEntryView $entry): AuditEntry => AuditEntry::of($entry, $keptFor, $tokenNames, $names), $read->entries);

        return new AuditEntryList($items, $read->nextCursor, $read->previousCursor, $read->totalSize, $read->totalSizeIsMore, $read->recordsNotFollowed);
    }
}
