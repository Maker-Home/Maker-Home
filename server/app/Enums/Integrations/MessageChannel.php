<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * The way a message is carried (docs/design.md section 14.1).
 */
enum MessageChannel: string
{
    case Email = 'email';
    case Text = 'text';
    case Chat = 'chat';

    /**
     * The ability a transport declares when it carries this channel.
     */
    public function ability(): MessageTransportAbility
    {
        return match ($this) {
            self::Email => MessageTransportAbility::CarriesEmail,
            self::Text => MessageTransportAbility::CarriesText,
            self::Chat => MessageTransportAbility::CarriesChat,
        };
    }
}
