<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Contracts\ActorContext;
use App\Support\Audit\Actor;
use Closure;

/**
 * The actor of this process's current unit of work, held in memory.
 *
 * One instance per application (a singleton), so a request, a job or a command sees one actor. The
 * worker sets a job's actor as the job starts and forgets it as it ends, so one job's actor never
 * carries into the next.
 */
final class CurrentActorContext implements ActorContext
{
    private ?Actor $actor = null;

    /**
     * The actor now, or null when nobody is set.
     */
    #[\Override]
    public function current(): ?Actor
    {
        return $this->actor;
    }

    /**
     * Set the actor until {@see forget()}.
     *
     * @param  Actor  $actor  Who is acting.
     */
    #[\Override]
    public function actAs(Actor $actor): void
    {
        $this->actor = $actor;
    }

    /**
     * Set nobody.
     */
    #[\Override]
    public function forget(): void
    {
        $this->actor = null;
    }

    /**
     * Run some work as one actor, then put back whoever was set before.
     *
     * @template TResult
     *
     * @param  Actor  $actor  Who is acting for the work.
     * @param  Closure(): TResult  $work  The work.
     * @return TResult What the work returned.
     */
    #[\Override]
    public function actingAs(Actor $actor, Closure $work): mixed
    {
        $before = $this->actor;
        $this->actor = $actor;
        try {
            return $work();
        } finally {
            $this->actor = $before;
        }
    }
}
