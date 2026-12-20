<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\SettingsReader;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageTransportAbility;
use App\Enums\Integrations\PluginState;
use App\Enums\Notifications\Channel;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\Destination;
use App\Support\Notifications\HandedTransport;
use App\Support\Notifications\NotificationSettings;
use App\Support\Notifications\TextSettings;
use App\Support\PublicId;

/**
 * The message transports a notification can be handed to (docs/design.md MSG-1, INT-4, INT-11): asked of
 * the plugin registry, by what each declares it carries, never by its name. Email goes by the first
 * transport, in name order, that carries email, unless a setting chooses one; a direct message or a post goes by the transport the
 * account or the destination is at. A transport is handed only inside its guard, and only while it is on.
 * Where the setting names the transport that sends email (INT-13), email goes by that one alone, and by
 * none while it is off or carries no email; texts go the same way by the transport their own setting
 * names, or the first that carries text. A channel no transport on carries is not offered at all
 * ({@see carried()}, NTF-6).
 */
final readonly class MessageTransports
{
    /**
     * @param  PluginRegistry  $registry  The plugins.
     * @param  SettingsReader  $settings  Which transport sends email.
     */
    public function __construct(
        private PluginRegistry $registry,
        private SettingsReader $settings,
    ) {}

    /**
     * The transport for one message, guarded: the first of {@see candidates()} that can be made; null when
     * none is on that carries it.
     *
     * @param  Channel  $channel  The channel.
     * @param  Destination  $destination  Where it goes.
     */
    public function for(Channel $channel, Destination $destination): ?HandedTransport
    {
        foreach ($this->candidates($channel, $destination->pluginRecordId) as $plugin) {
            $transport = $this->registry->messageTransport($plugin);
            if ($transport instanceof MessageTransportInterface) {
                return new HandedTransport($plugin, $transport);
            }
        }

        return null;
    }

    /**
     * Whether a transport that is on carries a channel (NTF-6), by the rule {@see for()} applies to a
     * destination of no plugin of its own: a channel no transport carries is not offered at all.
     *
     * @param  Channel  $channel  The channel.
     */
    public function carried(Channel $channel): bool
    {
        return $this->candidates($channel, null) !== [];
    }

    /**
     * The name the transport that carries a channel gives itself in its manifest, by the rule
     * {@see for()} applies to a destination of no plugin of its own: a screen names a channel by the plugin
     * that does the work, and the core names none. Null where none carries it.
     *
     * @param  Channel  $channel  The channel.
     */
    public function nameFor(Channel $channel): ?string
    {
        return ($this->candidates($channel, null)[0] ?? null)?->name();
    }

    /**
     * A transport that is on and carries a channel, by the row key of its record.
     *
     * @param  int  $recordId  The row key.
     * @param  Channel  $channel  The channel it must carry.
     */
    public function onByRecord(int $recordId, Channel $channel): ?InstalledPlugin
    {
        foreach ($this->registry->ofCapability(Capability::MessageTransportInterface) as $plugin) {
            if ($plugin->recordId === $recordId && self::carries($plugin, $channel)) {
                return $plugin;
            }
        }

        return null;
    }

    /**
     * An installed message transport by its public id, on or not; null for any other plugin.
     *
     * @param  PublicId  $pluginId  The id.
     */
    public function installed(PublicId $pluginId): ?InstalledPlugin
    {
        $plugin = $this->registry->find($pluginId->value);

        return $plugin !== null && $plugin->manifest->capability === Capability::MessageTransportInterface ? $plugin : null;
    }

    /**
     * What is wrong with the value of a setting that names the transport one channel goes by (INT-13,
     * LOG-5, INT-15): it is empty, or the id of a message transport that is on, fits, and declares it
     * carries the channel. One that is off or does not fit is handed nothing, so naming it would stop
     * every message the setting sends with nothing to say so: a transport is enabled first and named
     * after, and two on at once is normal.
     *
     * @param  string  $value  The setting's value, already of an id's shape or empty.
     * @param  Channel  $channel  The channel the setting sends on.
     * @return ?string Null when the value may be stored, or is stored and still sends.
     */
    public function settingProblem(string $value, Channel $channel): ?string
    {
        if ($value === '') {
            return null;
        }
        $pluginId = PublicId::fromText($value);
        $plugin = $pluginId instanceof PublicId ? $this->installed($pluginId) : null;
        if ($plugin === null || ! self::carries($plugin, $channel)) {
            return 'No installed message transport with this id '.($channel->isShared() ? 'posts to a destination' : 'carries '.$channel->value).'.';
        }
        if ($plugin->unfit !== null) {
            return "The {$plugin->name()} plugin does not fit: {$plugin->unfit}";
        }

        return $plugin->state === PluginState::InUse
            ? null : "The {$plugin->name()} plugin is off. Enable it first, then name it.";
    }

    /**
     * The transports that are on and may carry a channel, in name order: those of the destination's own
     * plugin where it has one; else, for email and for a text, the one its setting names, and none while
     * that one is off or does not carry the channel, or every one that carries it while the setting names
     * none; for a direct message or a post, every one that carries it.
     *
     * @param  Channel  $channel  The channel.
     * @param  ?int  $pluginRecordId  The row key of the destination's own plugin, or null.
     * @return list<InstalledPlugin>
     */
    private function candidates(Channel $channel, ?int $pluginRecordId): array
    {
        $chosen = $pluginRecordId !== null ? '' : match ($channel) {
            Channel::Email => $this->settings->text(NotificationSettings::EMAIL_TRANSPORT),
            Channel::Text => $this->settings->text(TextSettings::TRANSPORT),
            Channel::ChatDirectMessage, Channel::ChatChannel => '',
        };

        return array_values(array_filter(
            $this->registry->ofCapability(Capability::MessageTransportInterface),
            static fn (InstalledPlugin $plugin): bool => ($pluginRecordId === null || $plugin->recordId === $pluginRecordId)
                && ($chosen === '' || $plugin->id->value === $chosen)
                && self::carries($plugin, $channel),
        ));
    }

    /**
     * Whether a plugin is a message transport that declares it carries a channel, a destination too
     * for a post.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  Channel  $channel  The channel.
     */
    public static function carries(InstalledPlugin $plugin, Channel $channel): bool
    {
        return $plugin->manifest->capability === Capability::MessageTransportInterface
            && $plugin->can($channel->carriedAs()->ability())
            && (! $channel->isShared() || $plugin->can(MessageTransportAbility::PostsToDestinations));
    }
}
