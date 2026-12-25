<?php

declare(strict_types=1);

namespace App\Services\Activity;

use App\Contracts\Activity\ActivitySource;
use App\Enums\Activity\ActivityType;
use Illuminate\Container\Attributes\Singleton;

/**
 * Every type of line in a person's activity, each with its source (ADM-2). The part that keeps a type's
 * records adds its source once, under its type, from its own service provider's `boot()`, as a closure
 * that makes the source, so nothing a source depends on is made at boot in every process: it is made the
 * first time the type is asked, and once. A type has one source, so two parts that would each give one
 * type are refused at boot. One per process, so what the parts added is kept. A source gives its type, the
 * permissions that show it, whether reading it asks a reauthentication, and a person's lines older than a
 * given point, newest first, read from the records its part already keeps ({@see ActivitySource}), and a
 * line has one shape for every type (`ActivityLine`).
 */
#[Singleton]
final class ActivitySources
{
    /** @var array<string, \Closure(): ActivitySource> What makes each type's source, by the type's value. */
    private array $makers = [];

    /** @var array<string, ActivitySource> Each source made so far, by its type's value. */
    private array $made = [];

    /**
     * Add the source of one type of line.
     *
     * @param  ActivityType  $type  The type it gives, whose records its part keeps.
     * @param  \Closure(): ActivitySource  $source  What makes the source, called the first time the
     *                                              type is asked.
     *
     * @throws \LogicException When a source of that type is added already.
     */
    public function add(ActivityType $type, \Closure $source): void
    {
        if (isset($this->makers[$type->value])) {
            throw new \LogicException("The activity source of {$type->value} is added twice: one part gives a type of line.");
        }
        $this->makers[$type->value] = $source;
    }

    /**
     * The types a source is added for, in the order of the enum's cases.
     *
     * @return list<ActivityType>
     */
    public function types(): array
    {
        return array_values(array_filter(ActivityType::cases(), fn (ActivityType $type): bool => isset($this->makers[$type->value])));
    }

    /**
     * The source of a type, made once.
     *
     * @throws \LogicException When no source of the type is added, or the one made gives another type.
     */
    public function sourceOf(ActivityType $type): ActivitySource
    {
        if (! isset($this->makers[$type->value])) {
            throw new \LogicException("No activity source of {$type->value} is added.");
        }
        if (! isset($this->made[$type->value])) {
            $source = ($this->makers[$type->value])();
            if ($source->type() !== $type) {
                throw new \LogicException("The activity source added for {$type->value} gives {$source->type()->value}.");
            }
            $this->made[$type->value] = $source;
        }

        return $this->made[$type->value];
    }
}
