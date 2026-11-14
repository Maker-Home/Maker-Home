<?php

declare(strict_types=1);

namespace App\Support\Seams;

use App\Contracts\Billing\DueItemSource;

/**
 * The parts that bill something (docs/design.md PAY-33): each registers its {@see DueItemSource} here once,
 * from its own service provider's `boot()`, and the billing schedule asks every one. No list of sources is
 * kept in one file, and a source of a later round adds itself without editing this.
 */
final class DueItemSources
{
    /** @var array<class-string<DueItemSource>, DueItemSource> By the source's class. */
    private array $sources = [];

    /**
     * Register a source.
     *
     * @param  DueItemSource  $source  The source.
     *
     * @throws \LogicException When a source of its class is registered already.
     */
    public function add(DueItemSource $source): void
    {
        if (isset($this->sources[$source::class])) {
            throw new \LogicException('The source of things to bill '.$source::class.' is registered twice.');
        }
        $this->sources[$source::class] = $source;
    }

    /**
     * Every registered source, in the order they were registered.
     *
     * @return list<DueItemSource>
     */
    public function all(): array
    {
        return array_values($this->sources);
    }
}
