<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\ProviderAbility;
use App\Contracts\Capabilities\WebhookReceiver;

/**
 * The optional abilities of a {@see WebhookReceiver} (docs/design.md INT-4, SEC-26, PAY-54).
 */
enum WebhookReceiverAbility: string implements ProviderAbility
{
    /**
     * It proves a call that carries no signature by asking its sender back, from an address fixed in its
     * settings. Such a call is stored unproven at the door and proven by the job as its first step.
     */
    case AsksBack = 'asksBack';

    /**
     * It answers a call it has proven with a short plain text, for an outside system that checks an
     * address by what it answers, as a chat product does when its address is saved.
     */
    case AnswersWithText = 'answersWithText';
}
