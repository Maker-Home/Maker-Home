<?php

declare(strict_types=1);

namespace App\Services\Queues\Facts;

use App\Contracts\Queues\LeavingSource;
use App\Enums\Queues\HeldType;
use Illuminate\Container\Attributes\Singleton;

/**
 * Every type of thing a leaving person may still hold, each with its source (docs/design.md MEM-19). The
 * part that keeps a type's records adds its source once, under its case of {@see HeldType}, from its own
 * service provider's `boot()`, and the Leaving queue changes no line when a part lands.
 *
 * A part adds a closure that makes its source, so nothing a source depends on is built at boot in every
 * process: it is made the first time the queue is read, and once. A type has one source, so two parts that
 * would each give one type are refused at boot.
 *
 * One per process, so what the parts added is kept.
 */
#[Singleton]
final class LeavingSources
{
    /** @var array<string, \Closure(): LeavingSource> What makes each type's source, by the type's value. */
    private array $makers = [];

    /** @var array<string, LeavingSource> Each source made so far, by its type's value. */
    private array $made = [];

    /**
     * Add the source of one type of thing.
     *
     * @param  HeldType  $type  The type it counts, whose records its part keeps.
     * @param  \Closure(): LeavingSource  $source  What makes the source, called the first time it is asked.
     *
     * @throws \LogicException When a source of that type is added already.
     */
    public function add(HeldType $type, \Closure $source): void
    {
        if (isset($this->makers[$type->value])) {
            throw new \LogicException("The leaving source of {$type->value} is added twice: one part counts a type.");
        }
        $this->makers[$type->value] = $source;
    }

    /**
     * Every source added, each made once, in the order of the enum's cases.
     *
     * @return list<LeavingSource>
     *
     * @throws \LogicException When the source made for a type counts another.
     */
    public function sources(): array
    {
        $sources = [];
        foreach (HeldType::cases() as $type) {
            if (! isset($this->makers[$type->value])) {
                continue;
            }
            if (! isset($this->made[$type->value])) {
                $source = ($this->makers[$type->value])();
                if ($source->type() !== $type) {
                    throw new \LogicException("The leaving source added for {$type->value} counts {$source->type()->value}.");
                }
                $this->made[$type->value] = $source;
            }
            $sources[] = $this->made[$type->value];
        }

        return $sources;
    }
}
