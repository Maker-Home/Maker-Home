<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Capabilities\MessageTransport;
use App\Contracts\SettingsReader;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageTransportAbility;
use App\Enums\Integrations\ProviderWork;
use App\Enums\Notifications\Channel;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Integrations\InstalledProvider;
use App\Support\Notifications\Destination;
use App\Support\Notifications\HandedTransport;
use App\Support\Notifications\NotificationSettings;
use App\Support\PublicId;

/**
 * The message transports a notification can be handed to (docs/design.md MSG-1, INT-4, INT-11): asked of
 * the provider registry, by what each declares it carries, never by its name. Email goes by the first
 * transport, in name order, that carries email, unless a setting chooses one; a direct message or a post goes by the transport the
 * account or the place is at. A transport is handed only inside its guard, and only while it is on.
 * Where the setting names the transport that sends email (INT-13), email goes by that one alone, and by
 * none while it is off or carries no email.
 */
final readonly class MessageTransports
{
    /**
     * @param  ProviderRegistry  $registry  The providers.
     * @param  SettingsReader  $settings  Which transport sends email.
     */
    public function __construct(
        private ProviderRegistry $registry,
        private SettingsReader $settings,
    ) {}

    /**
     * The transport for one message, guarded; null when none is on that carries it.
     *
     * @param  Channel  $channel  The channel.
     * @param  Destination  $destination  Where it goes.
     */
    public function for(Channel $channel, Destination $destination): ?HandedTransport
    {
        $chosen = $channel === Channel::Email && $destination->providerRecordId === null ? $this->settings->text(NotificationSettings::EMAIL_TRANSPORT) : '';
        foreach ($this->registry->ofCapability(Capability::MessageTransport) as $provider) {
            if ($destination->providerRecordId !== null && $provider->recordId !== $destination->providerRecordId) {
                continue;
            }
            if ($chosen !== '' && $provider->id->value !== $chosen) {
                continue;
            }
            if (! self::carries($provider, $channel)) {
                continue;
            }
            $transport = $this->registry->messageTransport($provider);
            if ($transport instanceof MessageTransport) {
                return new HandedTransport($provider, $transport);
            }
        }

        return null;
    }

    /**
     * A transport that is on and carries a channel, by the row key of its record.
     *
     * @param  int  $recordId  The row key.
     * @param  Channel  $channel  The channel it must carry.
     */
    public function onByRecord(int $recordId, Channel $channel): ?InstalledProvider
    {
        foreach ($this->registry->ofCapability(Capability::MessageTransport) as $provider) {
            if ($provider->recordId === $recordId && self::carries($provider, $channel)) {
                return $provider;
            }
        }

        return null;
    }

    /**
     * An installed message transport by its public id, on or not; null for any other provider.
     *
     * @param  PublicId  $providerId  The id.
     */
    public function installed(PublicId $providerId): ?InstalledProvider
    {
        $provider = $this->registry->find($providerId->value);

        return $provider !== null && $provider->manifest->capability === Capability::MessageTransport ? $provider : null;
    }

    /**
     * What is wrong with the value of a setting that names the transport one channel goes by (INT-13,
     * LOG-5, INT-15): it is empty, or the id of a message transport in use, fitting, that declares it
     * carries the channel. One that is off, wound down or does not fit takes on no new work, so naming it
     * would stop every message the setting sends with nothing to say so: a transport is put in use
     * first and named after, and two in use at once is normal.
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
        $providerId = PublicId::fromText($value);
        $provider = $providerId instanceof PublicId ? $this->installed($providerId) : null;
        if ($provider === null || ! self::carries($provider, $channel)) {
            return 'No installed message transport with this id '.($channel->isShared() ? 'posts to a shared place' : 'carries '.$channel->value).'.';
        }
        if ($provider->unfit !== null) {
            return "The transport {$provider->name()} does not fit, so it takes on nothing: {$provider->unfit}";
        }

        return ProviderWork::New->allowedIn($provider->state)
            ? null : "The transport {$provider->name()} is {$provider->state->value}, so it takes on nothing new; put it in use first, then name it.";
    }

    /**
     * Whether a provider is a message transport that declares it carries a channel, a shared place too
     * for a post.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  Channel  $channel  The channel.
     */
    public static function carries(InstalledProvider $provider, Channel $channel): bool
    {
        return $provider->manifest->capability === Capability::MessageTransport
            && $provider->can($channel->carriedAs()->ability())
            && (! $channel->isShared() || $provider->can(MessageTransportAbility::ToSharedPlace));
    }
}
