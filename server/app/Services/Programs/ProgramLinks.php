<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Http\Resources\Programs\ProgramLink as ProgramLinkResource;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramLink;
use App\Support\Programs\ProgramLinkInput;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The links a program lists of its own (docs/design.md EVT-11): the one writer and reader of {@see ProgramLink}
 * rows.
 *
 * A program lists links of its own, each a title, a description and a web address, with no limit on their count, set whole by
 * whoever manages programs; no permission an instructor holds reaches them. A setting that changes nothing writes
 * nothing, each row written is in the audit trail, and nothing is announced. They are read through the program
 * wherever a session of it is shown, and never copied: a repeat, a session started from another and the daily job
 * that makes a run's next sessions take none of them. Who is given them on a session is who is given the session's
 * own links, so the session's reads ask that one rule. Nothing fetches an address.
 */
final readonly class ProgramLinks
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a setting runs in. Its default connection is asked at each call.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Set a program's links whole, in the order sent, under the program's lock: each place kept that is the same,
     * each changed one written over, those past the list removed and the new ones added. It asks no permission:
     * the operation's route asks it.
     *
     * @param  Program  $program  The program.
     * @param  list<ProgramLinkInput>  $links  Its links from now, in order.
     */
    public function set(Program $program, array $links): void
    {
        $this->connections->connection()->transaction(function () use ($program, $links): void {
            $locked = Program::query()->whereKey($program->id)->lockForUpdate()->firstOrFail();
            $rows = [];
            foreach (ProgramLink::query()->where('program_id', $locked->id)->orderBy('position')->get()->all() as $row) {
                $rows[$row->position] = $row;
            }
            foreach ($links as $position => $link) {
                $row = $rows[$position] ?? new ProgramLink(['program_id' => $locked->id, 'position' => $position]);
                unset($rows[$position]);
                if ($row->exists && $row->title === $link->title && $row->description === $link->description && $row->url === $link->url) {
                    continue;
                }
                $row->title = $link->title;
                $row->description = $link->description;
                $row->url = $link->url;
                $row->save();
            }
            foreach ($rows as $row) {
                $row->delete();
            }
        });
    }

    /**
     * The links of each of some programs, in their order, read in one statement for all of them.
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     * @return array<int, list<ProgramLinkResource>> By the programs' row keys; a program with none is left out.
     */
    public function of(array $programKeys): array
    {
        if ($programKeys === []) {
            return [];
        }
        $links = [];
        foreach (ProgramLink::query()->whereIn('program_id', $programKeys)->orderBy('program_id')->orderBy('position')->get()->all() as $row) {
            $links[$row->program_id][] = new ProgramLinkResource($row->title, $row->description, $row->url);
        }

        return $links;
    }
}
