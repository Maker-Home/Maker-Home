<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PluginOwnAbility;

/**
 * The calls of {@see PluginOwnAbility::ReportsStatus} (docs/design.md INT-4, INT-6, R575): a plugin of any
 * capability that declares it implements this beside its capability's contract, and gives a few short
 * details of itself for its page, such as which account it reads, and any problem with its settings that
 * stops it doing part of its work, such as a setting at its outside company that is off.
 *
 * It answers from its settings and its own store alone, and never calls its outside system, since it is
 * asked each time its page is read: a problem it met in its work it keeps in its store, and forgets once
 * the same work succeeds. It never names a secret, nor the value of a setting marked secret: the guard
 * refuses an answer that holds one, records it as a fault, and shows nothing of it.
 */
interface PluginStatus
{
    /**
     * The details it gives of itself, at most {@see PluginDetail::MOST_OWN} lines.
     *
     * @return list<PluginDetail>
     */
    public function details(): array;

    /**
     * The problems with its settings that stop it doing part of its work now, at most
     * {@see PluginProblem::MOST}; none where there are none.
     *
     * @return list<PluginProblem>
     */
    public function problems(): array;
}
