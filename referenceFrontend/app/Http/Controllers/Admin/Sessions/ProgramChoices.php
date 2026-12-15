<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\ProgramList;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\RecordChoices;
use Illuminate\Container\Attributes\Scoped;

/**
 * The programs the list of sessions and the list of people are filtered by (docs/design.md ADM-1, listPrograms):
 * the API's, asked only of a person who may see programs, up to the largest page it gives.
 */
#[Scoped]
final class ProgramChoices implements RecordChoices
{
    /** The most programs offered: the largest page the API gives. */
    private const int PROGRAMS = 200;

    /** Whether the read has been asked in this request. */
    private bool $askedOnce = false;

    /** @var ?PendingCall<ProgramList> The read asked; null until it is, or where the person may not make it. */
    private ?PendingCall $asked = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly CurrentPerson $access,
    ) {}

    /**
     * Ask for the read the choices are made of, in the request's pool, once, where the person may make it.
     */
    #[\Override]
    public function ask(): void
    {
        if ($this->askedOnce) {
            return;
        }
        $this->askedOnce = true;
        // listPrograms is public; the choices are every program, read for a holder of what readProgramNeighbors asks, the permission to read every program.
        if ($this->access->mayCall('readProgramNeighbors')) {
            $this->asked = $this->pool->listPrograms(limit: self::PROGRAMS);
        }
    }

    /**
     * The programs, each name by its id.
     *
     * @return ?array<string, string> Null where the person may not see programs, or the API refused.
     */
    #[\Override]
    public function choices(): ?array
    {
        $this->ask();
        $programs = $this->asked?->answer();
        if (! $programs instanceof ProgramList) {
            return null;
        }
        $choices = [];
        foreach ($programs->items as $program) {
            $choices[$program->id] = $program->name;
        }

        return $choices;
    }
}
