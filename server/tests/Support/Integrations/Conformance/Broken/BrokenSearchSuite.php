<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance\Broken;

use App\Contracts\Capabilities\SearchInterface;
use App\Enums\Integrations\SearchAbility;
use Tests\Support\Integrations\Conformance\SearchInterfaceConformance;
use Tests\Support\Integrations\FakeSearchPlugin;

/**
 * The search interface's conformance suite run against {@see BrokenSearchPlugin}, with one flaw or none,
 * so a test can run each case and see it pass for the faithful plugin and fail for a broken one. It is not
 * a test of its own: nothing collects it, and the test that uses it names each case it runs.
 */
final class BrokenSearchSuite extends SearchInterfaceConformance
{
    /** The plugin of the case being run. */
    private ?BrokenSearchPlugin $current = null;

    /** How the plugin is broken; null for not at all. */
    private ?BrokenSearchFlaw $flaw = null;

    /**
     * The suite against a plugin broken in one way, or not at all.
     *
     * @param  non-empty-string  $case  The case to be run.
     * @param  ?BrokenSearchFlaw  $flaw  The flaw.
     */
    public static function with(string $case, ?BrokenSearchFlaw $flaw): self
    {
        $suite = new self($case);
        $suite->flaw = $flaw;

        return $suite;
    }

    /**
     * The plugin, one for each case, so what the case wrote is known to it.
     */
    #[\Override]
    protected function plugin(): SearchInterface
    {
        return $this->current ??= new BrokenSearchPlugin($this->flaw);
    }

    /**
     * The abilities the fake declares.
     *
     * @return list<SearchAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        return FakeSearchPlugin::ABILITIES;
    }
}
