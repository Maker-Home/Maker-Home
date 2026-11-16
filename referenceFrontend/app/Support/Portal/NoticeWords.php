<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\Channel;
use App\Support\Admin\IntegrationWords;
use App\Support\Admin\Words;

/**
 * The words the member's notification pages use (docs/design.md NTF-3, POR-9): a notification named in
 * words from its key, as the admin's notification pages name it, since the API gives a person's choice
 * no name of its own; and the channels a notification goes on, in the order they are tried.
 */
final class NoticeWords
{
    /**
     * A notification's name: its key's dotted parts in words, each but the first in small letters, so
     * `security.passwordChanged` reads "Security: password changed". The key itself is never shown.
     *
     * @param  string  $notificationKey  The notification's key in the catalogue.
     */
    public static function name(string $notificationKey): string
    {
        return ucfirst(implode(': ', array_map(
            static fn (string $part): string => mb_strtolower(Words::of($part)),
            explode('.', $notificationKey),
        )));
    }

    /**
     * A channel in words: "Email", "Text message".
     *
     * @param  Channel|string  $channel  The channel, or a value this frontend does not know.
     */
    public static function channel(Channel|string $channel): string
    {
        return is_string($channel) ? Words::of($channel) : IntegrationWords::channel($channel);
    }

    /**
     * The channels chosen, in the order they are tried: "Email, then text message"; "Off" for none.
     *
     * @param  list<Channel|string>  $channels  The channels, in their order.
     */
    public static function chosen(array $channels): string
    {
        if ($channels === []) {
            return 'Off';
        }
        $words = array_map(static fn (Channel|string $channel): string => self::channel($channel), $channels);
        $first = array_shift($words);

        return $words === [] ? $first : $first.', then '.mb_strtolower(implode(', then ', $words));
    }

    /**
     * The sentence that says a choice was saved: "Security: password changed now goes by email, then
     * text message." or "Events: reminder is now off."
     *
     * @param  string  $notificationKey  The notification's key.
     * @param  list<Channel|string>  $channels  The channels it goes on now, in their order; none when it is off.
     */
    public static function saved(string $notificationKey, array $channels): string
    {
        $name = self::name($notificationKey);

        return $channels === [] ? $name.' is now off.' : $name.' now goes by '.mb_strtolower(self::chosen($channels)).'.';
    }

    /**
     * The channel's value, for a form's box.
     *
     * @param  Channel|string  $channel  The channel.
     */
    public static function value(Channel|string $channel): string
    {
        return is_string($channel) ? $channel : $channel->value;
    }
}
