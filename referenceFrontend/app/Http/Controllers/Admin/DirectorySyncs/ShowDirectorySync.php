<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\DirectorySyncs;

use App\ApiClient\ApiPool;
use App\ApiClient\DirectorySync;
use App\ApiClient\MailingListPeopleSet;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\PeopleSetRecordType;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\MailingLists\MailingListChoices;
use App\Http\Controllers\Admin\MailingLists\MailingListInput;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\DirectorySyncWords;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/directory-syncs/{directorySyncId}`: one directory sync's page, which is its form (docs/design.md
 * SLK-4, ADM-1, D317, readDirectorySync), under its head. Opened from the Directory sync page, whose address
 * its link carries ({@see DirectorySyncList}), it steps through that list (readDirectorySyncNeighbors); opened
 * from another page of the admin screens, as a program's, Back alone leads there ({@see OpenedFrom}); opened any
 * other way, Back alone leads to the Directory sync page.
 *
 * Its one section, Directory, holds the part of the directory it follows, open and filled in, as the add form
 * draws it ({@see MailingListChoices}), which the head's Save sends ({@see ChangeDirectorySync}); the record
 * the directory sync names is offered even where the add form would no longer offer it. Then, as text, its chat
 * service, its channel with whether it is private, whether it removes people, when it last synced, its status
 * and when it was added. A person who may not change directory syncs sees the fields and Save disabled with the
 * kit's words. More holds Stop syncing, drawn disabled for a person who may not stop one.
 */
final readonly class ShowDirectorySync
{
    /** The page's title where the API refuses it. */
    public const string TITLE = 'Directory sync';

    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'directorySyncChangeForm';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  MailingListChoices  $choices  The sets of people and their records.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list's address, for Back alone.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private AdminResponses $pages,
        private MailingListChoices $choices,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with where the page was opened from and what the last sending of its form left.
     * @param  string  $directorySyncId  The directory sync's id.
     */
    public function __invoke(Request $request, string $directorySyncId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $askedSync = $this->pool->readDirectorySync($directorySyncId);
        $askedSets = $this->choices->askSets();
        $sync = $askedSync->answer();
        if ($sync instanceof Refusal) {
            return $this->pages->refusedPage($sync, 'readDirectorySync', self::TITLE);
        }
        $sets = $this->choices->sets($askedSets);
        $records = $sets instanceof ShownRefusal ? [] : self::withOwnRecord($sync, $sets, $this->choices->records($sets));

        return new Response($this->views->make('admin.directorySyncs.show', [
            'sync' => $sync,
            'directory' => DirectorySyncWords::directory($sync, $sets instanceof ShownRefusal ? [] : $sets),
            'sets' => $sets,
            'records' => $records,
            'drawnRecords' => self::drawnRecords($sync, $sets),
            'drawn' => ChangeDirectorySync::drawn($sync),
            'saveWhyOff' => $this->access->mayCall('changeDirectorySync') ? null : NoPermission::WORDS,
            'etag' => RecordTags::forForm($request, ChangeDirectorySync::FORM, $sync->etag),
            // The neighbors are read once the directory sync is given, and only where the list opened it.
            'steps' => $this->stepping->steps($request, DirectorySyncList::ROUTE, DirectorySyncList::OPERATION, $directorySyncId, 'admin.directorySyncs.show', 'directorySyncId')
                ?? OpenedFrom::backAlone($request, $this->urls->route(DirectorySyncList::ROUTE), DirectorySyncWords::TITLE),
            'kept' => OpenedFrom::kept($request),
        ])->render());
    }

    /**
     * The record the directory sync names, chosen in its type's field, by the field's name: nothing where its
     * set names none or the sets could not be read.
     *
     * @param  DirectorySync  $sync  The directory sync.
     * @param  array<string, MailingListPeopleSet>|ShownRefusal  $sets  The sets listPeopleSets gave, by key, or the refusal of their read.
     * @return array<string, string>
     */
    private static function drawnRecords(DirectorySync $sync, array|ShownRefusal $sets): array
    {
        $type = self::recordType($sync, $sets);

        return $type === null || $sync->peopleSet->record === null ? [] : [MailingListInput::recordField($type) => $sync->peopleSet->record->id];
    }

    /**
     * The records each type offers, with the one the directory sync names among its type's choices where the
     * add form would no longer offer it, as a past session, so its select draws it chosen.
     *
     * @param  DirectorySync  $sync  The directory sync.
     * @param  array<string, MailingListPeopleSet>  $sets  The sets listPeopleSets gave, by key.
     * @param  array<string, array<string, string>|ShownRefusal>  $records  The records each type of record offers, by the type's value.
     * @return array<string, array<string, string>|ShownRefusal>
     */
    private static function withOwnRecord(DirectorySync $sync, array $sets, array $records): array
    {
        $type = self::recordType($sync, $sets);
        $record = $sync->peopleSet->record;
        if ($type === null || $record === null || ! is_array($records[$type->value] ?? null) || isset($records[$type->value][$record->id])) {
            return $records;
        }
        $records[$type->value][$record->id] = $record->name;

        return $records;
    }

    /**
     * The type of record the directory sync's set names; null for a set that names none, or where the sets
     * could not be read.
     *
     * @param  DirectorySync  $sync  The directory sync.
     * @param  array<string, MailingListPeopleSet>|ShownRefusal  $sets  The sets listPeopleSets gave, by key, or the refusal of their read.
     */
    private static function recordType(DirectorySync $sync, array|ShownRefusal $sets): ?PeopleSetRecordType
    {
        if ($sets instanceof ShownRefusal) {
            return null;
        }
        $key = $sync->peopleSet->set instanceof PeopleSetKey ? $sync->peopleSet->set->value : $sync->peopleSet->set;
        $type = ($sets[$key] ?? null)?->recordType;

        return $type instanceof PeopleSetRecordType ? $type : null;
    }
}
