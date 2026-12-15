<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Contracts\Sessions\SessionEnding;
use App\Models\Sessions\Session;
use Closure;

/**
 * Every part's {@see SessionEnding}, asked as one when a session's attendance is submitted (docs/design.md
 * INS-2, INS-3): the class times record each stop, and the instructor pay part keeps the arrangement in
 * force. Each part registers its own once, in its service provider's `boot()`, and none of them knows
 * another; they are asked in the order registered, inside the submission's transaction. What is worked out
 * from what the others record, as what each instructor earned is worked from the arrangement kept and the
 * stops recorded (INS-4), is registered to come last, and is asked after every other, in the order
 * registered.
 *
 *     $this->app->make(SessionEndings::class)->register(fn (): SessionEnding => $this->app->make(TimeEntrySessionEnding::class));
 *     $this->app->make(SessionEndings::class)->registerLast(fn (): SessionEnding => $this->app->make(EarningsAtSubmission::class));
 */
final class SessionEndings implements SessionEnding
{
    /** @var list<Closure(): SessionEnding> */
    private array $factories = [];

    /** @var list<Closure(): SessionEnding> Those asked after every other. */
    private array $lastFactories = [];

    /** @var ?list<SessionEnding> */
    private ?array $made = null;

    /**
     * Register one part's.
     *
     * @param  Closure(): SessionEnding  $factory  Makes it when a submission first needs it.
     *
     * @throws \LogicException When a submission has already asked for them.
     */
    public function register(Closure $factory): void
    {
        if ($this->made !== null) {
            throw new \LogicException('What ends with a class is registered while the application boots.');
        }
        $this->factories[] = $factory;
    }

    /**
     * Register one part's that is worked out from what the others record, to be asked after every other.
     *
     * @param  Closure(): SessionEnding  $factory  Makes it when a submission first needs it.
     *
     * @throws \LogicException When a submission has already asked for them.
     */
    public function registerLast(Closure $factory): void
    {
        if ($this->made !== null) {
            throw new \LogicException('What ends with a class is registered while the application boots.');
        }
        $this->lastFactories[] = $factory;
    }

    /**
     * Ask each part's, in the order registered, and then each registered to come last.
     *
     * @param  Session  $session  The class, its row locked by the submission.
     * @param  \DateTimeImmutable  $at  The moment of the submission.
     */
    #[\Override]
    public function recordEnding(Session $session, \DateTimeImmutable $at): void
    {
        $this->made ??= array_map(static fn (Closure $factory): SessionEnding => $factory(), [...$this->factories, ...$this->lastFactories]);
        foreach ($this->made as $ending) {
            $ending->recordEnding($session, $at);
        }
    }
}
