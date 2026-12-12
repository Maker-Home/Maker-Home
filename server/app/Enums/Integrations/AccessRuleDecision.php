<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\AccessRuleVerdict;

/**
 * What a plugin's access rule answered (docs/design.md INT-10): a case of {@see AccessRuleVerdict}.
 */
enum AccessRuleDecision: string
{
    /** The rule lets the person in, as far as it is concerned. */
    case Allow = 'allow';

    /** The rule keeps the person out, with a reason code of its own. */
    case Deny = 'deny';

    /** The rule has nothing to say about this request. */
    case NoOpinion = 'noOpinion';

    /** The rule could not answer, which counts as a denial; only the rules' caller gives it. */
    case Failed = 'failed';
}
