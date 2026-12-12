<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\PluginAbility;
use App\Contracts\Capabilities\WebhookReceiver;

/**
 * The optional abilities of a {@see WebhookReceiver} (docs/design.md INT-4, SEC-26, PAY-54).
 */
enum WebhookReceiverAbility: string implements PluginAbility
{
    /**
     * It verifies a webhook that carries no signature by asking its sender, from an address fixed in its
     * settings. Such a webhook is stored unverified at the door and verified by the job as its first step.
     */
    case VerifiesWithSender = 'verifiesWithSender';

    /**
     * It responds to a webhook it has verified with a short body, plain text or a short XML document, for
     * an outside system that checks an address by what it answers, as a chat product does when its
     * address is saved, or that reads such a document in response, as a text service does.
     */
    case RespondsWithBody = 'respondsWithBody';
}
