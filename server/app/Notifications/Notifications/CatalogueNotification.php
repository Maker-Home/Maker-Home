<?php

declare(strict_types=1);

namespace App\Notifications\Notifications;

use App\Contracts\Notifications\NotificationReason;
use App\Enums\Notifications\Channel;
use App\Services\Notifications\ChannelChoice;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use Illuminate\Notifications\Notification;

/**
 * One notification of the catalogue to one recipient, on Laravel's notification system (docs/design.md
 * NTF-1, NTF-4, NTF-6, NTF-9): the entry with its key, the recipient with the plain parameters and the
 * secret ones, and the id of what caused it.
 *
 * `via()` asks {@see ChannelChoice} which channels it may use, in the order they are tried. A notice
 * that goes everywhere is sent on every one; any other on the first, and a channel that fails hands it to
 * the next one allowed ({@see channelAfter()}). For a notice that may not be switched off that order goes
 * on past what the person chose, so a notice whose chosen channels all failed at hand-over still reaches
 * the person on a channel that works (NTF-3, NTF-6). `shouldSend()` is the check, made just before each channel sends, that its
 * reason still holds. A test send, which an admin makes to themselves on one channel, is not checked
 * and does not fall back.
 */
final class CatalogueNotification extends Notification
{
    /** @var ?list<Channel> The channels allowed, once asked. */
    private ?array $allowed = null;

    /**
     * @param  NotificationEntry  $entry  The notification.
     * @param  NotificationTarget  $target  The recipient and the values.
     * @param  string  $origin  The public id of what caused it.
     * @param  ChannelChoice  $choice  Decides the channels.
     * @param  ?NotificationReason  $reason  The check that its reason still holds; null when it always does.
     * @param  bool  $isTest  Whether it is an admin's test send.
     */
    public function __construct(
        public readonly NotificationEntry $entry,
        public readonly NotificationTarget $target,
        public readonly string $origin,
        private readonly ChannelChoice $choice,
        private readonly ?NotificationReason $reason = null,
        public readonly bool $isTest = false,
    ) {}

    /**
     * The channel classes to send on: every allowed one for a notice that goes everywhere, otherwise the
     * first allowed.
     *
     * @param  Recipient  $notifiable  The recipient, which the target names too.
     * @return list<class-string>
     */
    public function via(Recipient $notifiable): array
    {
        $allowed = $this->allowedChannels();
        if (! $this->entry->everywhere) {
            $allowed = array_slice($allowed, 0, 1);
        }

        return array_map(self::channelClass(...), $allowed);
    }

    /**
     * Whether it should still be sent, asked just before a channel sends it (NTF-4).
     *
     * @param  Recipient  $notifiable  The recipient.
     * @param  string  $channel  The channel class about to send.
     */
    public function shouldSend(Recipient $notifiable, string $channel): bool
    {
        return $this->isTest || $this->reason === null || $this->reason->isStillValid($this->entry, $this->target);
    }

    /**
     * The channel class to try when one fails (NTF-6): the next allowed after it, or, when it is no longer
     * allowed (its address was listed for a bounce), the first allowed; null when there is none, for a
     * notice that went on every channel already, and for a test send.
     *
     * @param  Channel  $failed  The channel that failed.
     * @return ?class-string
     */
    public function channelAfter(Channel $failed): ?string
    {
        if ($this->isTest || $this->entry->everywhere) {
            return null;
        }
        $allowed = $this->allowedChannels();
        $at = array_search($failed, $allowed, true);
        $next = $at === false ? ($allowed[0] ?? null) : ($allowed[$at + 1] ?? null);

        return $next === null ? null : self::channelClass($next);
    }

    /**
     * The class that sends on a channel.
     *
     * @param  Channel  $channel  The channel.
     * @return class-string
     */
    public static function channelClass(Channel $channel): string
    {
        return match ($channel) {
            Channel::Email => SendByEmail::class,
            Channel::ChatDirectMessage => SendByChatDirectMessage::class,
            Channel::ChatChannel => SendToChatChannel::class,
            Channel::Text => SendByText::class,
        };
    }

    /**
     * The channels allowed, in the order they are tried, asked once.
     *
     * @return list<Channel>
     */
    public function allowedChannels(): array
    {
        return $this->allowed ??= $this->choice->allowed($this->entry, $this->target, $this->origin);
    }
}
