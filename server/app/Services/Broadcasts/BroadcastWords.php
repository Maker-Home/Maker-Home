<?php

declare(strict_types=1);

namespace App\Services\Broadcasts;

use App\Contracts\SettingsReader;
use App\Enums\Broadcasts\BroadcastChannel;
use App\Support\Broadcasts\BroadcastMessageText;
use App\Support\System\SystemSettings;

/**
 * What each message of a broadcast says (docs/design.md MSG-4, MSG-5, MSG-9): the one maker of it, for the send,
 * a test and a preview alike, so a preview is what arrives.
 *
 * The admin's words are sent as written, plain text, with nothing read as markup. An email ends with the
 * address of the page that manages the recipient's subscriptions and the organization's postal address,
 * and its transport is given the one-click unsubscribe address beside it. A text ends with the line that
 * says how to stop texts. A post to a shared place is the short version alone.
 */
final readonly class BroadcastWords
{
    /** What ends every text of a broadcast (MSG-9). */
    public const string STOP_LINE = 'Reply STOP to end texts.';

    /** What comes before the address of the page that manages subscriptions. */
    public const string MANAGE_LINE = 'Unsubscribe, or choose the lists you get:';

    /** What a preview shows in place of a link of the recipient's own. */
    public const string PREVIEW_LINK = '(a link of the recipient\'s own)';

    /**
     * @param  SettingsReader  $settings  The postal address and the frontend's address.
     */
    public function __construct(private SettingsReader $settings) {}

    /**
     * A message on one channel.
     *
     * @param  BroadcastChannel  $channel  The channel.
     * @param  ?string  $subject  The long version's subject, for an email.
     * @param  string  $body  The version the channel carries, as written.
     * @param  ?string  $managePage  The address of the page that manages the recipient's subscriptions, for
     *                               an email; null in a preview, which shows that each recipient has one of
     *                               their own.
     */
    public function message(BroadcastChannel $channel, ?string $subject, string $body, ?string $managePage): BroadcastMessageText
    {
        return match ($channel) {
            BroadcastChannel::Email => new BroadcastMessageText($subject, $body."\n\n-- \n".self::MANAGE_LINE.' '.($managePage ?? self::PREVIEW_LINK)."\n".$this->postalAddress()),
            BroadcastChannel::Text => new BroadcastMessageText(null, $body."\n\n".self::STOP_LINE),
            BroadcastChannel::ChatChannel => new BroadcastMessageText(null, $body),
        };
    }

    /**
     * The organization's postal address, as it is set; empty while none is.
     */
    public function postalAddress(): string
    {
        return trim($this->settings->text(SystemSettings::ORGANIZATION_POSTAL_ADDRESS));
    }

    /**
     * The fields of the system's settings an email of a broadcast needs and that are empty, each with what it is
     * for: the postal address it ends with, and the frontend's address its link opens.
     *
     * @return array<string, string>
     */
    public function settingsNeeded(): array
    {
        $needed = [];
        if ($this->postalAddress() === '') {
            $needed[SystemSettings::ORGANIZATION_POSTAL_ADDRESS] = 'An email to a mailing list ends with the organization\'s postal address: set it first.';
        }
        if (trim($this->settings->text(SystemSettings::FRONTEND_ADDRESS)) === '') {
            $needed[SystemSettings::FRONTEND_ADDRESS] = 'An email to a mailing list carries a link to a page of the website that manages subscriptions: set the website\'s address first.';
        }

        return $needed;
    }
}
