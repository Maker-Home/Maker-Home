<?php

declare(strict_types=1);

namespace App\Services\Activity;

use App\Contracts\Activity\ActivitySource;
use App\Enums\Activity\ActivityKind;
use Illuminate\Container\Attributes\Singleton;

/**
 * Every kind of line in a person's activity, each with its source (docs/design.md ADM-2, R525). The
 * part that keeps a kind's records adds its source once, under its case of {@see ActivityKind}, from its
 * own service provider's `boot()`, and the activity part changes no line when a part lands.
 *
 * A part adds a closure that makes its source, so nothing a source depends on is built at boot in every
 * process: it is made the first time the kind is asked, and once. A kind has one source, so two parts
 * that would each give one kind are refused at boot.
 *
 * One per process, so what the parts added is kept.
 */
#[Singleton]
final class ActivitySources
{
    /** @var array<string, \Closure(): ActivitySource> What makes each kind's source, by the kind's value. */
    private array $makers = [];

    /** @var array<string, ActivitySource> Each source made so far, by its kind's value. */
    private array $made = [];

    /**
     * Add the source of one kind of line.
     *
     * @param  ActivityKind  $kind  The kind it gives, whose records its part keeps.
     * @param  \Closure(): ActivitySource  $source  What makes the source, called the first time the
     *                                              kind is asked.
     *
     * @throws \LogicException When a source of that kind is added already.
     */
    public function add(ActivityKind $kind, \Closure $source): void
    {
        if (isset($this->makers[$kind->value])) {
            throw new \LogicException("The activity source of {$kind->value} is added twice: one part gives a kind of line.");
        }
        $this->makers[$kind->value] = $source;
    }

    /**
     * The kinds a source is added for, in the order of the enum's cases.
     *
     * @return list<ActivityKind>
     */
    public function kinds(): array
    {
        return array_values(array_filter(ActivityKind::cases(), fn (ActivityKind $kind): bool => isset($this->makers[$kind->value])));
    }

    /**
     * The source of a kind, made once.
     *
     * @param  ActivityKind  $kind  A kind {@see kinds()} holds.
     *
     * @throws \LogicException When no source of the kind is added, or the one made gives another kind.
     */
    public function sourceOf(ActivityKind $kind): ActivitySource
    {
        if (! isset($this->makers[$kind->value])) {
            throw new \LogicException("No activity source of {$kind->value} is added.");
        }
        if (! isset($this->made[$kind->value])) {
            $source = ($this->makers[$kind->value])();
            if ($source->kind() !== $kind) {
                throw new \LogicException("The activity source added for {$kind->value} gives {$source->kind()->value}.");
            }
            $this->made[$kind->value] = $source;
        }

        return $this->made[$kind->value];
    }
}
