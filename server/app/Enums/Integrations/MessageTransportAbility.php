<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\MessageReplies;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\PersistentPlaceKeeper;
use App\Contracts\Capabilities\PlaceMemberKeeper;
use App\Contracts\Capabilities\PluginAbility;
use App\Contracts\Capabilities\SharedPlacePoster;

/**
 * The optional abilities of a {@see MessageTransportInterface} (docs/design.md INT-4, section 14.1). An
 * ability that adds calls is a PHP interface of its own, which a plugin that declares the ability also
 * implements ({@see interface()}); the others say what a call of the contract itself may be asked.
 */
enum MessageTransportAbility: string implements PluginAbility
{
    /** It carries a message by email. */
    case CarriesEmail = 'carriesEmail';

    /** It carries a message by text. */
    case CarriesText = 'carriesText';

    /** It carries a message by chat. */
    case CarriesChat = 'carriesChat';

    /**
     * It carries a message to a shared place, a mailing list or a channel, as well as to one person, and
     * lists the places a post may go to (MSG-12).
     */
    case ToSharedPlace = 'toSharedPlace';

    /** It reports bounces and complaints back, through the incoming calls it receives. */
    case ReportsDeliveries = 'reportsDeliveries';

    /** It finds a person's account on its channel by their email address. */
    case FindsAccountByEmail = 'findsAccountByEmail';

    /** It keeps the members of a shared place: it lists, creates and joins places, reads their members, and adds and removes accounts (SLK-1). */
    case KeepsPlaceMembers = 'keepsPlaceMembers';

    /**
     * It keeps an announcement in the persistent part of a shared place, such as a channel's description:
     * it reads the text the part holds and writes a text there (MSG-12).
     */
    case KeepsPersistentPlaces = 'keepsPersistentPlaces';

    /**
     * It hands in the replies people send to a message it carried (EVT-46): the core gives it the taker of
     * replies, {@see MessageReplies}, which it calls as it processes the calls it receives, and a message that may
     * be answered carries a reply token, which it places where its product carries a reply, or ignores where
     * its product threads replies itself. It adds no call: the replies arrive through the incoming calls.
     */
    case ReceivesReplies = 'receivesReplies';

    /**
     * The PHP interface of the calls this ability adds, which a plugin that declares it implements; null for
     * one that adds no call.
     *
     * @return ?class-string
     */
    public function interface(): ?string
    {
        return match ($this) {
            self::KeepsPlaceMembers => PlaceMemberKeeper::class,
            self::ToSharedPlace => SharedPlacePoster::class,
            self::KeepsPersistentPlaces => PersistentPlaceKeeper::class,
            self::CarriesEmail, self::CarriesText, self::CarriesChat, self::ReportsDeliveries, self::FindsAccountByEmail, self::ReceivesReplies => null,
        };
    }
}
