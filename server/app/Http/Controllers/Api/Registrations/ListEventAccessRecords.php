<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\Access\AccessRegistrations;
use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Access\AccessAction;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\Registrations\ListEventAccessRecordsRequest;
use App\Http\Resources\Access\AccessRecord;
use App\Http\Resources\Access\AccessRecordList;
use App\Models\Events\Event;
use App\Services\Access\AccessRecordFilters;
use App\Services\Access\AccessRecords;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List an event's access record (docs/design.md EVT-37, EVT-39, ACC-13, AUD-2): every check made with start of a
 * class pass of a registration for the event, allowed or refused, an ask left out since it acted on nothing,
 * and every entry that a door was kept unlocked by itself for the event, together, newest first, each the
 * access record's entry as listAccessRecords gives it, with the registration the pass is for. A replaced pass's checks are kept.
 * Whoever sees every registration of events reads it, with a recent reauthentication, as the access
 * record is read (SEC-8, SEC-59). It shows no more than the class's registrations show the same caller:
 * an entry whose person the caller may not see is left out, as their registration is (R129); an unlock
 * entry names no person and is never left out for one. Those are
 * left out of a page after it is read, so the filter by result is taken only from a caller who sees the
 * name of everyone, and is otherwise refused, as the list of people refuses a filter on a field the
 * caller may not see: a page's size would tell how many checks of people the caller is not given the
 * filter keeps. A refusal is counted as a security event. The Access
 * log on a class's registrations page reads it when the page opens, and again for allowed or refused
 * alone. Each reading is recorded as a sensitive read on each person it names.
 */
final readonly class ListEventAccessRecords
{
    /**
     * @param  AccessRecords  $records  The entries and their answers.
     * @param  AccessRegistrations  $registrations  The passes of the event's registrations.
     * @param  PermissionAnswer  $permissions  Whether the caller sees every name for everyone, as a filter asks.
     * @param  RefusedPermissions  $refusals  Counts a refused filter as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     */
    public function __construct(
        private AccessRecords $records,
        private AccessRegistrations $registrations,
        private PermissionAnswer $permissions,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
    ) {}

    /**
     * One page of the event's access record.
     *
     * @param  ListEventAccessRecordsRequest  $request  The filter and the page.
     * @param  Event  $eventId  The event the path named.
     * @return AccessRecordList|Refusal A refusal with code `permissionMissing` for the filter from a
     *                                  caller who does not see every name, `secondFactorNeeded` where
     *                                  only their roles would let them and those powers are not live, or
     *                                  `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListEventAccessRecordsRequest $request, Event $eventId): AccessRecordList|Refusal
    {
        $caller = Caller::of($request);
        if ($request->allowed() !== null) {
            $everyone = $this->permissions->holdsForEveryRecord($caller, VisibilityClass::Name->seenWith());
            if ($everyone !== true) {
                $this->after->run(function () use ($caller): void {
                    $this->refusals->refusedPermission($caller->logName());
                });

                return $everyone;
            }
        }
        $page = $this->records->page($request->page(), new AccessRecordFilters(
            within: null,
            allowed: $request->allowed(),
            classPasses: $this->registrations->classPassKeysOfEvent($eventId->id),
            action: AccessAction::Start,
            unlocksOfEvent: $eventId->id,
        ));
        if ($page instanceof Refusal) {
            return $page;
        }

        $shown = array_values(array_filter($this->records->answers($page->items, $caller), static fn (AccessRecord $entry): bool => $entry->action === AccessAction::Unlock || $entry->person !== null));

        return new AccessRecordList($shown, $page->nextCursor);
    }
}
