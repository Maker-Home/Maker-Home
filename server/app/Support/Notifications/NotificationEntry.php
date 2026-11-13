<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Contracts\Notifications\NotificationReason;
use App\Contracts\Notifications\NotificationReceivers;
use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Support\PublicId;

/**
 * One notification in the catalogue (docs/design.md NTF-1, NTF-3, NTF-9, MSG-2), as the part it belongs
 * to declares it from its own service provider.
 *
 * Its key; the hook that causes it, with the class that says who a hook of that name tells and with what
 * values; who it tells; the channels it may use, in the order they are tried; whether a person may
 * switch it off, which a notice about their own money, registrations, waiver, certifications, security
 * or a closure may not (NTF-3); whether it goes on every channel the person has, whatever they chose,
 * as some security notices do (NTF-9); when it goes; its default wording on each of its channels; a
 * made-up value for each parameter, which a preview and a test send are filled with; which parameters
 * are secret (a link that carries a secret, a code), so are put in the message and kept nowhere else
 * (R42, LOG-3); and, for a notification sent later than what caused it, the check that its reason still
 * holds (NTF-4).
 */
final readonly class NotificationEntry
{
    /** The pattern a key keeps, as the contract's `notificationKey` has it. */
    public const string KEY_PATTERN = '/^[a-z][A-Za-z]*(\.[a-z][A-Za-z]*)*$/';

    /** The most characters a key has. */
    public const int KEY_MAX_LENGTH = 80;

    /**
     * @param  string  $key  Its key in the catalogue.
     * @param  ?HookName  $hook  The hook that causes it; null for one a part sends by itself.
     * @param  ?class-string<NotificationReceivers>  $receivers  Who a hook of that name tells; null without a hook.
     * @param  Audience  $audience  Who it tells.
     * @param  list<Channel>  $channels  The channels it may use, in the order they are tried.
     * @param  bool  $canBeTurnedOff  Whether a person may switch it off entirely.
     * @param  bool  $everywhere  Whether it goes on every channel the person has (NTF-9).
     * @param  Timing  $timing  When it goes.
     * @param  list<Wording>  $defaults  Its default wording, one for each of its channels.
     * @param  array<string, string>  $samples  A made-up value for each parameter, plain and secret.
     * @param  list<string>  $secretParameters  The names of the parameters that are secret.
     * @param  ?class-string<NotificationReason>  $reason  The check that its reason still holds; null when it always does.
     * @param  list<PublicId>  $roleIds  The roles told, for a notification to a role (NTF-5).
     *
     * @throws \InvalidArgumentException When the entry contradicts itself: a key of the wrong shape, no
     *                                   channel, wording for another channel or naming a parameter it has
     *                                   no value for, a personal notice on a shared place, a hook with no
     *                                   receivers.
     */
    public function __construct(
        public string $key,
        public ?HookName $hook,
        public ?string $receivers,
        public Audience $audience,
        public array $channels,
        public bool $canBeTurnedOff,
        public bool $everywhere,
        public Timing $timing,
        public array $defaults,
        public array $samples,
        public array $secretParameters = [],
        public ?string $reason = null,
        public array $roleIds = [],
    ) {
        if (preg_match(self::KEY_PATTERN, $key) !== 1 || strlen($key) > self::KEY_MAX_LENGTH) {
            throw new \InvalidArgumentException("The notification key {$key} is not of the catalogue's shape.");
        }
        if ($channels === [] || count(array_unique(array_map(static fn (Channel $channel): string => $channel->value, $channels))) !== count($channels)) {
            throw new \InvalidArgumentException("The notification {$key} names each of its channels once, and at least one.");
        }
        foreach ($channels as $channel) {
            if ($channel->isShared() === $audience->isPersonal()) {
                throw new \InvalidArgumentException("The notification {$key}: a notice to people is never posted to a shared place, and one to a shared place goes nowhere else (SLK-9).");
            }
        }
        $worded = array_map(static fn (Wording $wording): string => $wording->channel->value, $defaults);
        $named = array_map(static fn (Channel $channel): string => $channel->value, $channels);
        sort($worded);
        sort($named);
        if ($worded !== $named) {
            throw new \InvalidArgumentException("The notification {$key} has one default wording for each of its channels.");
        }
        foreach ($defaults as $wording) {
            $unknown = $this->unknownParameters($wording);
            if ($unknown !== []) {
                throw new \InvalidArgumentException("The notification {$key}'s wording names a parameter it has no value for: ".implode(', ', $unknown).'.');
            }
        }
        if (array_diff($secretParameters, array_keys($samples)) !== []) {
            throw new \InvalidArgumentException("The notification {$key} has a made-up value for each secret parameter.");
        }
        if (($hook === null) !== ($receivers === null)) {
            throw new \InvalidArgumentException("The notification {$key} names who it tells when, and only when, a hook causes it.");
        }
    }

    /**
     * Whether it may use a channel.
     *
     * @param  Channel  $channel  The channel.
     */
    public function uses(Channel $channel): bool
    {
        return in_array($channel, $this->channels, true);
    }

    /**
     * Its default wording on one of its channels.
     *
     * @param  Channel  $channel  The channel.
     *
     * @throws \LogicException When it does not use the channel.
     */
    public function defaultWording(Channel $channel): Wording
    {
        foreach ($this->defaults as $wording) {
            if ($wording->channel === $channel) {
                return $wording;
            }
        }
        throw new \LogicException("The notification {$this->key} does not use the channel {$channel->value}.");
    }

    /**
     * The names of its plain parameters, which a message's record keeps.
     *
     * @return list<string>
     */
    public function plainParameters(): array
    {
        return array_values(array_diff(array_keys($this->samples), $this->secretParameters));
    }

    /**
     * The parameters a wording names that this notification has no value for.
     *
     * @param  Wording  $wording  The wording.
     * @return list<string>
     */
    public function unknownParameters(Wording $wording): array
    {
        return array_values(array_diff($wording->parameters(), array_keys($this->samples)));
    }

    /**
     * The plain values of a target, the secret ones taken out and every declared plain one present, which
     * is what a message's record keeps (R42).
     *
     * @param  NotificationTarget  $target  The target.
     * @return array<string, string>
     */
    public function recordedParameters(NotificationTarget $target): array
    {
        $recorded = [];
        foreach ($this->plainParameters() as $name) {
            $recorded[$name] = $target->parameters[$name] ?? '';
        }

        return $recorded;
    }
}
