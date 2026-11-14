<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\PluginAbility;

/**
 * The optional abilities of a {@see MessageTransportInterface} (docs/design.md INT-4, section 14.1).
 */
enum MessageTransportAbility: string implements PluginAbility
{
    /** It carries a message by email. */
    case CarriesEmail = 'carriesEmail';

    /** It carries a message by text. */
    case CarriesText = 'carriesText';

    /** It carries a message by chat. */
    case CarriesChat = 'carriesChat';

    /** It carries a message to a shared place, a mailing list or a channel, as well as to one person. */
    case ToSharedPlace = 'toSharedPlace';

    /** It reports bounces and complaints back, through the incoming calls it receives. */
    case ReportsDeliveries = 'reportsDeliveries';

    /** It finds a person's account on its channel by their email address. */
    case FindsAccountByEmail = 'findsAccountByEmail';
}
