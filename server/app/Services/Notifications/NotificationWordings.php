<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\Channel;
use App\Models\Integrations\ProviderRecord;
use App\Models\Notifications\NotificationSharedPlace;
use App\Models\Notifications\NotificationWording;
use App\Support\Api\StandardRefusals;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\SharedPlace;
use App\Support\Notifications\Wording;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * A notification's wording and its shared places, as an admin left them (docs/design.md NTF-1, SLK-5):
 * a row over the default its part declares for each channel an admin changed, and the places a
 * notification to a shared place is posted to. Wording set back to the default leaves no row, so a
 * later change to the default reaches it.
 *
 * A notice the system sends to a starting role, the board's among them, oversees the people who may
 * change its wording, so a wording of it keeps every parameter its default for that channel names: it
 * can be put in other words and never made to say nothing of the act (D127, NTF-5).
 */
final readonly class NotificationWordings
{
    /**
     * @param  ConnectionInterface  $database  The transaction a change runs in.
     * @param  MessageTransports  $transports  The transports a shared place may be at.
     */
    public function __construct(
        private ConnectionInterface $database,
        private MessageTransports $transports,
    ) {}

    /**
     * The wording on one channel: the admin's, or the default.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  Channel  $channel  One of its channels.
     */
    public function wordingOf(NotificationEntry $entry, Channel $channel): Wording
    {
        $row = NotificationWording::query()->where('notification_key', $entry->key)->where('channel', $channel->value)->first();

        return $row === null ? $entry->defaultWording($channel) : new Wording($channel, $row->subject, $row->body);
    }

    /**
     * The wording on each of its channels, in its order.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @return list<Wording>
     */
    public function wordingsOf(NotificationEntry $entry): array
    {
        return array_map(fn (Channel $channel): Wording => $this->wordingOf($entry, $channel), $entry->channels);
    }

    /**
     * The shared places it is posted to, in the order they were chosen.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @return list<SharedPlace>
     *
     * @throws \LogicException When a place's transport has no public id, which only a broken row can be.
     */
    public function sharedPlacesOf(NotificationEntry $entry): array
    {
        $rows = NotificationSharedPlace::query()->where('notification_key', $entry->key)->orderBy('id')->get();
        $providerIds = ProviderRecord::query()->whereKey($rows->pluck('provider_id')->all())->pluck('public_id', 'id')->all();
        $places = [];
        foreach ($rows as $row) {
            $id = PublicId::fromText((string) ($providerIds[$row->provider_id] ?? ''));
            if (! $id instanceof PublicId) {
                throw new \LogicException('A shared place names its transport.');
            }
            $places[] = new SharedPlace($id, $row->place);
        }

        return $places;
    }

    /**
     * Change the wording sent, on the channels sent, and replace the shared places when they are sent.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  ?list<Wording>  $wordings  The new wording, one or more of its channels; null to leave it.
     * @param  ?list<SharedPlace>  $places  The new shared places, whole; null to leave them.
     * @return true|Refusal A refusal with code `malformed` for wording on a channel the notification
     *                      does not use, twice on one channel, naming a parameter it has no value for, or
     *                      with a subject its channel does not take (no subject or a blank one on email,
     *                      one on chat, one naming a secret value),
     *                      and for a shared place given to a notification that tells people (SLK-9);
     *                      `wordingDropsParameter` for wording of a notice to a starting role that leaves
     *                      out a parameter its default on that channel names; `unknownReference` for a
     *                      place at a provider that is not a transport able to post to one.
     */
    public function change(NotificationEntry $entry, ?array $wordings, ?array $places): true|Refusal
    {
        $problems = [];
        $seen = [];
        foreach ($wordings ?? [] as $index => $wording) {
            if (! $entry->uses($wording->channel)) {
                $problems["wording.{$index}.channel"] = 'The notification does not use this channel.';
            } elseif (in_array($wording->channel, $seen, true)) {
                $problems["wording.{$index}.channel"] = 'Each channel is worded once.';
            } elseif ($entry->unknownParameters($wording) !== []) {
                $problems["wording.{$index}.body"] = 'This names a value the notification does not have: '.implode(', ', $entry->unknownParameters($wording)).'.';
            } elseif ($entry->subjectProblem($wording) !== null) {
                $problems["wording.{$index}.subject"] = (string) $entry->subjectProblem($wording);
            }
            $seen[] = $wording->channel;
        }
        if ($places !== null && $places !== [] && $entry->audience->isPersonal()) {
            $problems['sharedPlaces'] = 'A notice to people is never posted to a shared place.';
        }
        if ($problems !== []) {
            return StandardRefusals::malformed($problems);
        }
        $dropped = [];
        foreach ($wordings ?? [] as $index => $wording) {
            $missing = $entry->startingRoleKeys === [] ? [] : array_values(array_diff($entry->defaultWording($wording->channel)->parameters(), $wording->parameters()));
            if ($missing !== []) {
                $dropped["wording.{$index}.body"] = 'A notice to a starting role keeps every value its default names: '.implode(', ', $missing).'.';
            }
        }
        if ($dropped !== []) {
            return new Refusal(RefusalCode::WordingDropsParameter, 'This notice tells an act that oversees the people who may word it, so its wording keeps every value it names.', 'A wording of a notice to a starting role names every parameter its default on that channel names.', $dropped);
        }
        $placeRows = [];
        foreach ($places ?? [] as $index => $place) {
            $provider = $this->transports->installed($place->providerId);
            if ($provider?->recordId === null || ! MessageTransports::carries($provider, Channel::ChatChannel)) {
                return new Refusal(RefusalCode::UnknownReference, 'One of the shared places is at no transport that can post to it.', 'Each shared place names an installed message transport that declares it carries chat to a shared place.', ["sharedPlaces.{$index}.providerId" => 'No such transport posts to a shared place.']);
            }
            $placeRows[] = ['provider_id' => $provider->recordId, 'place' => $place->place];
        }

        return $this->database->transaction(function () use ($entry, $wordings, $places, $placeRows): true {
            foreach ($wordings ?? [] as $wording) {
                $this->keepWording($entry, $wording);
            }
            if ($places !== null) {
                $this->replacePlaces($entry, $placeRows);
            }

            return true;
        });
    }

    /**
     * Keep one channel's wording: a row when it differs from the default, none when it is the default.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  Wording  $wording  The wording.
     */
    private function keepWording(NotificationEntry $entry, Wording $wording): void
    {
        $row = NotificationWording::query()->where('notification_key', $entry->key)->where('channel', $wording->channel->value)->lockForUpdate()->first();
        $default = $entry->defaultWording($wording->channel);
        if ($wording->subject === $default->subject && $wording->body === $default->body) {
            $row?->delete();

            return;
        }
        $row ??= new NotificationWording(['notification_key' => $entry->key, 'channel' => $wording->channel]);
        $row->fill(['subject' => $wording->subject, 'body' => $wording->body]);
        if ($row->isDirty()) {
            $row->save();
        }
    }

    /**
     * Replace the shared places with the ones given, keeping those that stay.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  list<array{provider_id: int, place: string}>  $placeRows  The places, by transport row key.
     */
    private function replacePlaces(NotificationEntry $entry, array $placeRows): void
    {
        $wanted = [];
        foreach ($placeRows as $row) {
            $wanted[$row['provider_id'].':'.$row['place']] = $row;
        }
        foreach (NotificationSharedPlace::query()->where('notification_key', $entry->key)->orderBy('id')->lockForUpdate()->get() as $existing) {
            $key = $existing->provider_id.':'.$existing->place;
            if (isset($wanted[$key])) {
                unset($wanted[$key]);

                continue;
            }
            $existing->delete();
        }
        foreach ($wanted as $row) {
            (new NotificationSharedPlace(['notification_key' => $entry->key, ...$row]))->save();
        }
    }
}
