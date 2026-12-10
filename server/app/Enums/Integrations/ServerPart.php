<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * The part of the server that calls a plugin interface (docs/design.md INT-19), in plain words.
 */
enum ServerPart: string
{
    /** Payments: checkout, charges, refunds and saved methods. */
    case Payments = 'payments';

    /** Messages: email, texts and chat. */
    case Messages = 'messages';

    /** Events: their listings in other places. */
    case Events = 'events';

    /** Imports from another system. */
    case Imports = 'imports';

    /** Files: signed agreements, photos and exports. */
    case Files = 'files';

    /** Security: the challenge in front of a public form. */
    case Security = 'security';

    /** Backups kept off the server. */
    case Backups = 'backups';

    /** Access: the decision whether a person may enter or use a tool. */
    case Access = 'access';

    /** Pricing: the price quote and its taxes. */
    case Pricing = 'pricing';

    /** Integrations: the plugins themselves, how they are made and the calls they receive. */
    case Integrations = 'integrations';
}
