<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Programs;

use App\ApiClient\ApiPool;
use App\ApiClient\DirectorySyncList;
use App\ApiClient\DirectorySyncTransport;
use App\ApiClient\PendingCall;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\DirectorySyncs\DirectorySyncTransports;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * What the Synced program directory card of a program's page draws (docs/design.md SLK-4, SLK-12,
 * listDirectorySyncs): the directory syncs that follow the people who completed the program, read with the
 * set `completedProgram` and the program's id, or the list's refusal as the page shows it; null for a person
 * who may not call `listDirectorySyncs`, for whom nothing is read. Where the program has none, the chat services
 * that sync channels ({@see DirectorySyncTransports}), which name the card's button, drawn disabled where
 * there is none; empty otherwise. The page draws the button and Stop syncing disabled where the person may not
 * make their call (`createDirectorySync`, `removeDirectorySync`).
 */
final readonly class ProgramDirectorySyncCard
{
    /** The part of the program's page the button's save and Stop syncing redraw. */
    public const string PART = 'programDirectorySync';

    /** The most directory syncs the card reads: a program usually has one. */
    private const int MOST = 50;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  DirectorySyncTransports  $services  The chat services that sync channels.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  RefusalsForPeople  $refusals  The list's refusal, as the page shows it.
     */
    public function __construct(
        private ApiPool $pool,
        private DirectorySyncTransports $services,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The program's syncs, added to the request's pool, as {@see of()} reads them; null where the person may
     * not list syncs.
     *
     * @param  string  $programId  The program's id.
     * @return ?PendingCall<DirectorySyncList>
     */
    public function ask(string $programId): ?PendingCall
    {
        return $this->access->mayCall('listDirectorySyncs') ? $this->pool->listDirectorySyncs(PeopleSetKey::CompletedProgram, $programId, limit: self::MOST) : null;
    }

    /**
     * The card's facts.
     *
     * @param  string  $programId  The program's id.
     * @param  ?PendingCall<DirectorySyncList>  $asked  The program's syncs, asked ({@see ask()}); null to read them here.
     * @return array{list: DirectorySyncList|ShownRefusal|null, services: list<DirectorySyncTransport>}
     */
    public function of(string $programId, ?PendingCall $asked = null): array
    {
        $list = null;
        $services = [];
        if ($this->access->mayCall('listDirectorySyncs')) {
            $listed = ($asked ?? $this->pool->listDirectorySyncs(PeopleSetKey::CompletedProgram, $programId, limit: self::MOST))->answer();
            $list = $listed instanceof Refusal ? $this->refusals->forPerson($listed, 'listDirectorySyncs') : $listed;
            $services = $list instanceof DirectorySyncList && $list->items === [] ? $this->services->orNone() : [];
        }

        return [
            'list' => $list,
            'services' => $services,
        ];
    }
}
