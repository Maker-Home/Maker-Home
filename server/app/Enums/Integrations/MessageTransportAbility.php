<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\ChatChannelDescription;
use App\Contracts\Capabilities\ChatChannelMembership;
use App\Contracts\Capabilities\MessageDestinations;
use App\Contracts\Capabilities\MessageReplies;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\PluginAbility;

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
     * It carries a message to a destination, a mailing list or a chat channel, as well as to one person,
     * and lists the destinations a post may go to (MSG-12).
     */
    case PostsToDestinations = 'postsToDestinations';

    /** It reports bounces and complaints back, through the webhooks it receives. */
    case ReportsDeliveries = 'reportsDeliveries';

    /** It finds a person's account on its channel by their email address. */
    case FindsAccountByEmail = 'findsAccountByEmail';

    /** It manages the members of a chat channel: it lists, creates and joins chat channels, lists their members, and adds and removes accounts (SLK-1). */
    case ManagesChatChannelMembers = 'managesChatChannelMembers';

    /**
     * It keeps an announcement in a chat channel's description: it gets the text the description holds and
     * sets a text there (MSG-12).
     */
    case ManagesChatChannelDescriptions = 'managesChatChannelDescriptions';

    /**
     * It hands in the replies people send to a message it carried (EVT-46): the core gives it the handler of
     * replies, {@see MessageReplies}, which it calls as it handles the webhooks it receives, and a message that
     * may be answered carries a reply token, which it places where its product carries a reply, or ignores
     * where its product threads replies itself. It adds no call: the replies arrive through the webhooks.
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
            self::ManagesChatChannelMembers => ChatChannelMembership::class,
            self::PostsToDestinations => MessageDestinations::class,
            self::ManagesChatChannelDescriptions => ChatChannelDescription::class,
            self::CarriesEmail, self::CarriesText, self::CarriesChat, self::ReportsDeliveries, self::FindsAccountByEmail, self::ReceivesReplies => null,
        };
    }
}
