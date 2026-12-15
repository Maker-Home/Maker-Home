<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Programs;

use App\Http\Requests\Programs\SetProgramLinksRequest;
use App\Http\Resources\Programs\Program;
use App\Models\Programs\Program as ProgramRecord;
use App\Services\Programs\ProgramLinks;
use App\Services\Programs\ProgramResources;
use App\Support\Api\Caller;
use App\Support\Programs\ProgramForAudience;

/**
 * Set the links a program lists of its own (docs/design.md EVT-11): a video every session of it uses, a page to
 * read before coming, each a title and a web address, with no limit on their count, sent whole, so one call adds,
 * edits, removes and orders them. Whoever manages programs sets them, and a key given the permission does too; no
 * permission an instructor holds reaches them. Every session of the program shows them, after the program's
 * documents and before its own links, to whoever is given the session's links; they are read through the program
 * and never copied to a session. Nothing fetches an address, and nothing is announced; each change is in the audit
 * trail. It answers the program as its read gives it to the caller.
 */
final readonly class SetProgramLinks
{
    /**
     * @param  ProgramLinks  $links  Keeps the links.
     * @param  ProgramResources  $resources  The program as its read gives it to the caller.
     */
    public function __construct(
        private ProgramLinks $links,
        private ProgramResources $resources,
    ) {}

    /**
     * Set them.
     *
     * @param  SetProgramLinksRequest  $request  The links, whole.
     * @param  ProgramRecord|ProgramForAudience  $programId  The program the path names.
     */
    public function __invoke(SetProgramLinksRequest $request, ProgramRecord|ProgramForAudience $programId): Program
    {
        $program = ProgramForAudience::programOf($programId);
        $this->links->set($program, $request->links());

        return $this->resources->program($program->refresh(), Caller::of($request));
    }
}
