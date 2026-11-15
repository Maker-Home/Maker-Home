<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\Capabilities\PluginFact;
use App\Contracts\Capabilities\PluginFactReporter;
use App\Enums\Integrations\PluginOwnAbility;

/**
 * The case every capability's conformance suite holds a plugin to for what it says of itself
 * (docs/design.md INT-4, R575): a plugin that implements {@see PluginFactReporter}, as one that declares
 * {@see PluginOwnAbility::ReportsFacts} does, says a few short lines, each a label and a value, and says
 * the same each time it is asked, since it answers from its settings and its own store and asks its
 * outside system nothing. That it names no secret is the guard's to hold, which shows no line of an
 * answer that does.
 */
trait FactCases
{
    /**
     * The plugin under test, whatever its capability.
     */
    abstract protected function reportingPlugin(): object;

    public function test_what_it_says_of_itself_is_a_few_short_lines_and_the_same_each_time(): void
    {
        $plugin = $this->reportingPlugin();
        if (! $plugin instanceof PluginFactReporter) {
            // A plugin that says nothing of itself has nothing to hold here.
            $this->addToAssertionCount(1);

            return;
        }

        $first = $plugin->facts();
        $again = $plugin->facts();

        $this->assertNotSame([], $first, 'A plugin that says something of itself says at least one line.');
        $this->assertLessThanOrEqual(PluginFact::MOST_OWN, count($first));
        foreach ($first as $fact) {
            $this->assertNotSame('', trim($fact->label.$fact->value), 'Each line says something.');
        }
        $this->assertEquals($first, $again, 'It answers from what it keeps, so it says the same each time.');
    }
}
