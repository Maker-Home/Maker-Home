<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\Imports\ImportLinkType;
use App\Enums\Sessions\ProgramType;
use App\Models\Imports\ImportLink;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Support\Imports\ProgramNameMatch;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The programs of type Event in use that a source's sessions belong to and no link of the source names, and
 * the link that names each, so that the import follows the source for it (MIG-2, MIG-6).
 *
 * A program is one to link where it has at least one session, a live link of type `event` from the source
 * leads to every session of it, and no live link of type `program` from the source leads from its name,
 * compared as titles are, to another program. One with a session no link of the source leads to, or with no
 * session, is a person's or not the import's to decide, and is left. A source's title is linked once, so of
 * two such programs whose names compare the same only the first, by name and id, is linked. Its link is the
 * one the import writes as it makes a program, with no digest kept, so the next run writes the source's
 * facts to the program whole and keeps the digest then.
 */
final readonly class UnlinkedEventPrograms
{
    /** A program to link. */
    public const string LINK = 'link';

    /** A program one of whose sessions no link of the source leads to. */
    public const string UNLINKED_SESSION = 'unlinkedSession';

    /** A program with no session. */
    public const string NO_SESSION = 'noSession';

    /** A program whose name the source's link of type `program` leads from to another program. */
    public const string NAME_TAKEN = 'nameTaken';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a link is written in. Its default connection is asked at each call.
     * @param  ImportLinks  $links  The source's links to programs and sessions.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ImportLinks $links,
    ) {}

    /**
     * Each program of type Event in use that no live link of type `program` from the source leads to, with
     * what is done with it, in name order.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @return list<array{program: Program, outcome: string}> Each program, and one of this class's outcomes.
     */
    public function list(int $pluginId): array
    {
        $linkedPrograms = array_values($this->links->linkedOfType($pluginId, ImportLinkType::Program));
        $programs = Program::query()->where('type', ProgramType::EventProgram->value)->whereNull('retired_at')
            ->whereNotIn('id', $linkedPrograms)->orderBy('name')->orderBy('id')->get()->all();
        if ($programs === []) {
            return [];
        }
        $linkedSessions = array_flip($this->links->linkedOfType($pluginId, ImportLinkType::Event));
        $sessions = [];
        $unlinked = [];
        foreach (array_chunk(array_map(static fn (Program $program): int => $program->id, $programs), 1000) as $chunk) {
            foreach (Session::query()->whereIn('program_id', $chunk)->orderBy('id')->get(['id', 'program_id']) as $session) {
                $sessions[(int) $session->program_id] = true;
                if (! isset($linkedSessions[$session->id])) {
                    $unlinked[(int) $session->program_id] = true;
                }
            }
        }
        $claimed = [];
        $listed = [];
        foreach ($programs as $program) {
            $name = ProgramNameMatch::normalized($program->name);
            $outcome = match (true) {
                ! isset($sessions[$program->id]) => self::NO_SESSION,
                isset($unlinked[$program->id]) => self::UNLINKED_SESSION,
                isset($claimed[$name]) || $this->links->find($pluginId, ImportLinkType::Program, $name) !== null => self::NAME_TAKEN,
                default => self::LINK,
            };
            if ($outcome === self::LINK) {
                $claimed[$name] = true;
            }
            $listed[] = ['program' => $program, 'outcome' => $outcome];
        }

        return $listed;
    }

    /**
     * Link the source's title, the program's name compared as titles are, to a program, in a transaction of
     * its own, as the import links a program it makes.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  Program  $program  A program {@see list()} gives to link.
     */
    public function link(int $pluginId, Program $program): void
    {
        $this->connections->connection()->transaction(fn (): ImportLink => $this->links->link($pluginId, ImportLinkType::Program, ProgramNameMatch::normalized($program->name), $program->id));
    }
}
