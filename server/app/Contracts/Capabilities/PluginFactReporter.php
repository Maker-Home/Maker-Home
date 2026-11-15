<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PluginOwnAbility;

/**
 * The call of {@see PluginOwnAbility::ReportsFacts} (docs/design.md INT-4, R575): a plugin of any
 * capability that declares it implements this beside its capability's contract, and says a few short
 * things of itself for its page, such as which account it reads.
 *
 * It answers from its settings and its own store alone, and never calls its outside system, since it is
 * asked each time its page is read. It never names a secret, nor the value of a setting marked secret:
 * the guard refuses an answer that holds one, records it as a fault, and shows no line of it.
 */
interface PluginFactReporter
{
    /**
     * What it says of itself, at most {@see PluginFact::MOST_OWN} lines.
     *
     * @return list<PluginFact>
     */
    public function facts(): array;
}
