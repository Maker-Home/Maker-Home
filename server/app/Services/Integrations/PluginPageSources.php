<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Integrations\PluginPageSource;
use App\Enums\Integrations\Capability;
use Illuminate\Container\Attributes\Singleton;

/**
 * What each capability's part adds to the pages of its plugins (docs/design.md INT-6, R575). The part
 * that owns a capability adds its source once, under that capability, from its own service provider's
 * `boot()`, and the plugins part changes no line when a part lands.
 *
 * A part adds a closure that makes its source, so nothing a source depends on is built at boot in every
 * process: it is made the first time a plugin of the capability is read, and once. A capability has one
 * source, so two parts that would each give one are refused at boot.
 *
 * One per process, so what the parts added is kept.
 */
#[Singleton]
final class PluginPageSources
{
    /** @var array<string, \Closure(): PluginPageSource> What makes each capability's source, by the capability's value. */
    private array $makers = [];

    /** @var array<string, PluginPageSource> Each source made so far, by its capability's value. */
    private array $made = [];

    /**
     * Add the source of one capability.
     *
     * @param  Capability  $capability  The capability whose part it belongs to.
     * @param  \Closure(): PluginPageSource  $source  What makes the source, called the first time it is asked.
     *
     * @throws \LogicException When a source of that capability is added already.
     */
    public function add(Capability $capability, \Closure $source): void
    {
        if (isset($this->makers[$capability->value])) {
            throw new \LogicException("The page source of {$capability->value} is added twice: one part owns a capability.");
        }
        $this->makers[$capability->value] = $source;
    }

    /**
     * The source of a capability, made once; null where its part adds none, and for a plugin that names
     * no capability.
     *
     * @param  ?Capability  $capability  The capability; null for a plugin that brings only an access rule.
     *
     * @throws \LogicException When the one made gives another capability.
     */
    public function sourceOf(?Capability $capability): ?PluginPageSource
    {
        if ($capability === null || ! isset($this->makers[$capability->value])) {
            return null;
        }
        if (! isset($this->made[$capability->value])) {
            $source = ($this->makers[$capability->value])();
            if ($source->capability() !== $capability) {
                throw new \LogicException("The page source added for {$capability->value} gives {$source->capability()->value}.");
            }
            $this->made[$capability->value] = $source;
        }

        return $this->made[$capability->value];
    }
}
