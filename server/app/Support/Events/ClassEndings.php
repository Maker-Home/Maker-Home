<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Contracts\Events\ClassEnding;
use App\Models\Events\Event;
use Closure;

/**
 * Every part's {@see ClassEnding}, asked as one when a class's attendance is submitted (docs/design.md
 * INS-2, INS-3): the class times record each stop, and the instructor pay part keeps the arrangement in
 * force. Each part registers its own once, in its service provider's `boot()`, and none of them knows
 * another; they are asked in the order registered, inside the submission's transaction. What is worked out
 * from what the others record, as what each instructor earned is worked from the arrangement kept and the
 * stops recorded (INS-4), is registered to come last, and is asked after every other, in the order
 * registered.
 *
 *     $this->app->make(ClassEndings::class)->register(fn (): ClassEnding => $this->app->make(TimeEntryClassEnding::class));
 *     $this->app->make(ClassEndings::class)->registerLast(fn (): ClassEnding => $this->app->make(EarningsAtSubmission::class));
 */
final class ClassEndings implements ClassEnding
{
    /** @var list<Closure(): ClassEnding> */
    private array $factories = [];

    /** @var list<Closure(): ClassEnding> Those asked after every other. */
    private array $lastFactories = [];

    /** @var ?list<ClassEnding> */
    private ?array $made = null;

    /**
     * Register one part's.
     *
     * @param  Closure(): ClassEnding  $factory  Makes it when a submission first needs it.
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
     * @param  Closure(): ClassEnding  $factory  Makes it when a submission first needs it.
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
     * @param  Event  $event  The class, its row locked by the submission.
     * @param  \DateTimeImmutable  $at  The moment of the submission.
     */
    #[\Override]
    public function recordEnding(Event $event, \DateTimeImmutable $at): void
    {
        $this->made ??= array_map(static fn (Closure $factory): ClassEnding => $factory(), [...$this->factories, ...$this->lastFactories]);
        foreach ($this->made as $ending) {
            $ending->recordEnding($event, $at);
        }
    }
}
