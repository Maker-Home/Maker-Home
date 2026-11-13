<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\Audit\Actor;
use Closure;

/**
 * Who is acting, for the audit path (docs/design.md AUD-1, AUD-4, AUD-5, OPS-31).
 *
 * Each origin sets it where the work begins: the API layer for a request, the worker for a job, an
 * import for its run, and a command for the person it acts for. Nothing else does. The audit path reads
 * it at every write and refuses a write when nobody is set, so no record changes without someone known
 * to be acting.
 */
interface ActorContext
{
    /**
     * The actor now, or null when nobody is set.
     */
    public function current(): ?Actor;

    /**
     * Set the actor for the rest of this unit of work, until {@see forget()}: the request, the job, the
     * command run.
     *
     * @param  Actor  $actor  Who is acting.
     */
    public function actAs(Actor $actor): void;

    /**
     * Set nobody, as at the end of a unit of work.
     */
    public function forget(): void;

    /**
     * Run some work as one actor, then put back whoever was set before, whatever the work does.
     *
     * @template TResult
     *
     * @param  Actor  $actor  Who is acting for the work.
     * @param  Closure(): TResult  $work  The work.
     * @return TResult What the work returned.
     */
    public function actingAs(Actor $actor, Closure $work): mixed;
}
