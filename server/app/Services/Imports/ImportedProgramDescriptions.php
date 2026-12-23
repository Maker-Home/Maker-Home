<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Enums\ActorOrigin;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Audit\AuditReader;
use App\Support\Imports\ReadPause;
use App\Support\Refusal;

/**
 * The programs an import source's events made, with the source's events that are sessions of each and
 * whether a person has changed each one's description since, and a read of those events in full, so that a
 * description the import wrote can be brought up to what the source holds now (MIG-6, MIG-25, EVT-1).
 *
 * A program is one in use that a live link of type `program` from the source leads to, and its sessions are
 * those a live link of type `event` from the source leads to whose program it is, by the source's ids for
 * them; its description was changed by a person where an entry of the audit trail after the one that made it
 * changed `description` from anywhere but the command line, since the command line changes a program's
 * description only through the one-off that refreshes it. The source's events are read in full by their ids,
 * a few at a time, as the import reads them, and a read the source refuses as unavailable, as one over the
 * outside system's limit of requests a minute is, is asked again after a minute, up to {@see LIMIT_TRIES}
 * times in a row, since other runs may be reading the same account; any other refusal is answered at once.
 */
final readonly class ImportedProgramDescriptions
{
    /** The field of a program, as the trail names it, that a person may have changed. */
    private const string FIELD = 'description';

    /** How many times in a row a read refused as unavailable is asked again. */
    public const int LIMIT_TRIES = 5;

    /** How long, in seconds, before a read refused as unavailable is asked again. */
    public const int LIMIT_WAIT_SECONDS = 60;

    /**
     * @param  ImportLinks  $links  The source's links to programs and sessions.
     * @param  AuditReader  $audit  Whether a person changed a program's description.
     * @param  ReadPause  $pause  Waits before a refused read is asked again.
     */
    public function __construct(
        private ImportLinks $links,
        private AuditReader $audit,
        private ReadPause $pause,
    ) {}

    /**
     * The programs a source made, in name order.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @return list<array{program: Program, sessionIds: list<string>, changedByPerson: bool}> Each program, the
     *                                                                                        source's ids for
     *                                                                                        its sessions, and
     *                                                                                        whether a person
     *                                                                                        changed its
     *                                                                                        description.
     */
    public function of(int $pluginId): array
    {
        $programKeys = array_values(array_unique($this->links->linkedOfType($pluginId, ImportLinkType::Program)));
        if ($programKeys === []) {
            return [];
        }
        $programs = Program::query()->whereIn('id', $programKeys)->whereNull('retired_at')->orderBy('name')->orderBy('id')->get()->all();
        $sessionIds = [];
        $linkedSessions = array_flip($this->links->linkedOfType($pluginId, ImportLinkType::Event));
        if ($linkedSessions !== []) {
            foreach (array_chunk(array_keys($linkedSessions), 1000) as $chunk) {
                foreach (Session::query()->whereIn('id', $chunk)->whereIn('program_id', $programKeys)->orderBy('id')->get(['id', 'program_id']) as $session) {
                    $sessionIds[(int) $session->program_id][] = (string) $linkedSessions[$session->id];
                }
            }
        }
        $changed = array_flip($this->audit->changedSinceMade(
            (new Program)->getAuditRecordType(),
            self::FIELD,
            array_values(array_map(static fn (Program $program): string => $program->public_id, $programs)),
            ActorOrigin::CommandLine,
        ));

        return array_values(array_map(static fn (Program $program): array => [
            'program' => $program,
            'sessionIds' => $sessionIds[$program->id] ?? [],
            'changedByPerson' => isset($changed[$program->public_id]),
        ], $programs));
    }

    /**
     * Read some of the source's events in full, by their ids, {@see ImportEngine::FULL_READ_EVENTS} at a
     * time and a page at a time. A source that gives more than was asked is read only for what was. A page
     * refused as unavailable is asked again after {@see LIMIT_WAIT_SECONDS}, up to {@see LIMIT_TRIES} times
     * in a row, each wait told first.
     *
     * @param  ImportSourceInterface  $source  The source, guarded.
     * @param  list<string>  $sessionIds  The source's ids for the sessions.
     * @param  \Closure(int): void  $waiting  Told, with the try from 1, before each wait.
     * @return array<string, ImportedRecord>|Refusal Each session read, by the source's id; the refusal that stopped the read.
     */
    public function read(ImportSourceInterface $source, array $sessionIds, \Closure $waiting): array|Refusal
    {
        $read = [];
        foreach (array_chunk($sessionIds, ImportEngine::FULL_READ_EVENTS) as $chunk) {
            $asked = array_fill_keys($chunk, true);
            $cursor = null;
            $given = [];
            do {
                $request = new ImportRequest(ImportType::Events, $cursor, null, ImportEngine::PAGE, null, false, $chunk);
                $page = $source->fetch($request);
                for ($try = 1; $page instanceof Refusal && $page->code === RefusalCode::Unavailable && $try <= self::LIMIT_TRIES; $try++) {
                    $waiting($try);
                    $this->pause->wait(self::LIMIT_WAIT_SECONDS);
                    $page = $source->fetch($request);
                }
                if ($page instanceof Refusal) {
                    return $page;
                }
                foreach ($page->records as $record) {
                    if ($record->type === ImportType::Events && isset($asked[$record->externalId])) {
                        $read[$record->externalId] ??= $record;
                    }
                }
                $cursor = $page->nextCursor;
                if ($cursor !== null && isset($given[$cursor])) {
                    break;
                }
                if ($cursor !== null) {
                    $given[$cursor] = true;
                }
            } while ($cursor !== null);
        }

        return $read;
    }
}
