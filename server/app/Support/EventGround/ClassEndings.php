<?php

declare(strict_types=1);

namespace App\Support\EventGround;

use App\Contracts\EventGround\ClassEnding;
use App\Models\Events\Event;
use Closure;

/**
 * Every part's {@see ClassEnding}, asked as one when a class's attendance is submitted (docs/design.md
 * INS-2, INS-3): the class times record each stop, and the instructor pay part keeps the arrangement in
 * force. Each part registers its own once, in its service provider's `boot()`, and none of them knows
 * another; they are asked in the order registered, inside the submission's transaction.
 *
 *     $this->app->make(ClassEndings::class)->register(fn (): ClassEnding => $this->app->make(TimeEntryClassEnding::class));
 */
final class ClassEndings implements ClassEnding
{
    /** @var list<Closure(): ClassEnding> */
    private array $factories = [];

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
     * Ask each part's, in the order registered.
     *
     * @param  Event  $event  The class, its row locked by the submission.
     * @param  \DateTimeImmutable  $at  The moment of the submission.
     */
    #[\Override]
    public function ending(Event $event, \DateTimeImmutable $at): void
    {
        $this->made ??= array_map(static fn (Closure $factory): ClassEnding => $factory(), $this->factories);
        foreach ($this->made as $ending) {
            $ending->ending($event, $at);
        }
    }
}
