<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Programs;

use App\ApiClient\ApiPool;
use App\ApiClient\DirectorySync;
use App\ApiClient\DirectorySyncList;
use App\ApiClient\DirectorySyncTransport;
use App\ApiClient\PendingCall;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\Program;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\DirectorySyncs\DirectorySyncTransports;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * What the Synced program directory card of a program's page draws (docs/design.md SLK-4, SLK-12,
 * listDirectorySyncs): the directory syncs that follow the program's directory, the people who completed it,
 * read with the set `completedProgram` and the program's id, and the holders of each certification it
 * grants, read with the set `certificationHolders` and the certification's id, all in one round; or the
 * first refusal as the page shows it; null for a person who may not call `listDirectorySyncs`, for whom
 * nothing is read. Where the program has none, the chat services that sync channels
 * ({@see DirectorySyncTransports}), which name the card's button, drawn disabled where there is none; empty
 * otherwise. The page draws the button and Stop syncing disabled where the person may not make their call
 * (`createDirectorySync`, `removeDirectorySync`).
 */
final readonly class ProgramDirectorySyncCard
{
    /** The part of the program's page the button's save and Stop syncing redraw. */
    public const string PART = 'programDirectorySync';

    /** The most directory syncs the card reads of each directory: a program usually has one. */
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
     * The program's syncs, as {@see of()} reads them: the completers' first, as the program's read gave them
     * under its include `directorySyncs`, or added to the request's pool where it did not, then each
     * certification's holders', added to the pool; null where the person may not list syncs.
     *
     * @param  Program  $program  The program.
     * @return ?list<PendingCall<DirectorySyncList>|DirectorySyncList>
     */
    public function ask(Program $program): ?array
    {
        if (! $this->access->mayCall('listDirectorySyncs')) {
            return null;
        }
        $asked = [$program->included->directorySyncs ?? $this->pool->listDirectorySyncs(PeopleSetKey::CompletedProgram, $program->id, limit: self::MOST)];
        foreach ($program->grantedCertifications ?? [] as $certification) {
            $asked[] = $this->pool->listDirectorySyncs(PeopleSetKey::CertificationHolders, $certification->id, limit: self::MOST);
        }

        return $asked;
    }

    /**
     * The card's facts.
     *
     * @param  Program  $program  The program.
     * @param  ?list<PendingCall<DirectorySyncList>|DirectorySyncList>  $asked  The program's syncs, asked ({@see ask()}); null to read them here.
     * @return array{list: list<DirectorySync>|ShownRefusal|null, services: list<DirectorySyncTransport>}
     */
    public function of(Program $program, ?array $asked = null): array
    {
        $list = null;
        $services = [];
        $asked ??= $this->ask($program);
        if ($asked !== null) {
            $list = [];
            foreach ($asked as $call) {
                $listed = $call instanceof PendingCall ? $call->answer() : $call;
                if ($listed instanceof Refusal) {
                    $list = $this->refusals->forPerson($listed, 'listDirectorySyncs');

                    break;
                }
                array_push($list, ...$listed->items);
            }
            $services = $list === [] ? $this->services->orNone() : [];
        }

        return [
            'list' => $list,
            'services' => $services,
        ];
    }
}
