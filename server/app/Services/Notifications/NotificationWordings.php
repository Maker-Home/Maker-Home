<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\WordingVersion;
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
 * A notification's wording and its shared places, as an admin left them (docs/design.md NTF-1, SLK-5,
 * D201): a row over the default its part declares for each version, the long or the short, that an
 * admin changed, and the places a notification to a shared place is posted to. Wording is never kept
 * for a channel: a channel carries one of the two versions. Wording set back to the default leaves no
 * row, so a later change to the default reaches it.
 *
 * A notice the system sends to a starting role, the board's among them, oversees the people who may
 * change its wording, so a wording of it keeps every parameter its default in that version names, in
 * each version there is: it can be put in other words and never made to say nothing of the act (D127,
 * NTF-5, R299).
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
     * The wording in one version its channels carry: the admin's, or the default.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  WordingVersion  $version  A version one of its channels carries.
     *
     * @throws \LogicException When none of its channels carries the version.
     */
    public function wordingOf(NotificationEntry $entry, WordingVersion $version): Wording
    {
        $default = $entry->defaultWording($version);
        $row = NotificationWording::query()->where('notification_key', $entry->key)->where('version', $version->value)->first();

        return $row === null ? $default : new Wording($version, $row->subject, $row->body);
    }

    /**
     * The wording in each version its channels carry, the long first.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @return list<Wording>
     */
    public function wordingsOf(NotificationEntry $entry): array
    {
        return array_map(fn (WordingVersion $version): Wording => $this->wordingOf($entry, $version), $entry->versions());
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
     * What is wrong with a wording an admin sent for a notification, by the field of the version it is
     * sent as (`longVersion.subject`, `shortVersion.body`, or the version itself where none of the
     * notification's channels carries it); empty when nothing is. A wording that would leave out a
     * parameter a notice to a starting role keeps is not judged here ({@see droppedParameters()}).
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  Wording  $wording  The wording.
     * @return array<string, string>
     */
    public static function problemsOf(NotificationEntry $entry, Wording $wording): array
    {
        $field = self::fieldOf($wording->version);
        if (! $entry->carries($wording->version)) {
            return [$field => "The notification has no {$wording->version->value} version: none of its channels carries it."];
        }
        $unknown = $entry->unknownParameters($wording);
        if ($unknown !== []) {
            return ["{$field}.body" => 'This names a value the notification does not have: '.implode(', ', $unknown).'.'];
        }
        $subjectProblem = $entry->subjectProblem($wording);

        return $subjectProblem === null ? [] : ["{$field}.subject" => $subjectProblem];
    }

    /**
     * The parameters a wording of a notice to a starting role leaves out of those its default in the
     * same version names (NTF-5, R299); empty for a notice to anyone else, and for a wording that keeps
     * them all.
     *
     * @param  NotificationEntry  $entry  The notification, which carries the wording's version.
     * @param  Wording  $wording  The wording.
     * @return list<string>
     */
    public static function droppedParameters(NotificationEntry $entry, Wording $wording): array
    {
        return $entry->startingRoleKeys === [] ? [] : array_values(array_diff($entry->defaultWording($wording->version)->parameters(), $wording->parameters()));
    }

    /**
     * The field of the API a version's wording is sent and answered under.
     *
     * @param  WordingVersion  $version  The version.
     */
    public static function fieldOf(WordingVersion $version): string
    {
        return $version->value.'Version';
    }

    /**
     * Change the wording in the versions sent, and replace the shared places when they are sent.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  list<Wording>  $wordings  The new wording, each of a version of its own; empty to leave it.
     * @param  ?list<SharedPlace>  $places  The new shared places, whole; null to leave them.
     * @return true|Refusal A refusal with code `malformed` for wording in a version none of the
     *                      notification's channels carries, naming a parameter it has no value for, or
     *                      with a subject its version does not take (no subject or a blank one in the
     *                      long version, one in the short, one naming a secret value), and for a shared
     *                      place given to a notification that tells people (SLK-9);
     *                      `wordingDropsParameter` for wording of a notice to a starting role that leaves
     *                      out a parameter its default in that version names; `unknownReference` for a
     *                      place at a provider that is not a transport able to post to one.
     *
     * @throws \LogicException When two wordings sent are of one version, which the request prevents.
     */
    public function change(NotificationEntry $entry, array $wordings, ?array $places): true|Refusal
    {
        $versions = array_map(static fn (Wording $wording): string => $wording->version->value, $wordings);
        if (count(array_unique($versions)) !== count($versions)) {
            throw new \LogicException('Each version of a wording is sent once.');
        }
        $problems = [];
        foreach ($wordings as $wording) {
            $problems = [...$problems, ...self::problemsOf($entry, $wording)];
        }
        if ($places !== null && $places !== [] && $entry->audience->isPersonal()) {
            $problems['sharedPlaces'] = 'A notice to people is never posted to a shared place.';
        }
        if ($problems !== []) {
            return StandardRefusals::malformed($problems);
        }
        $dropped = [];
        foreach ($wordings as $wording) {
            $missing = self::droppedParameters($entry, $wording);
            if ($missing !== []) {
                $dropped[self::fieldOf($wording->version).'.body'] = 'A notice to a starting role keeps every value its default names: '.implode(', ', $missing).'.';
            }
        }
        if ($dropped !== []) {
            return new Refusal(RefusalCode::WordingDropsParameter, 'This notice tells an act that oversees the people who may word it, so its wording keeps every value it names.', 'A wording of a notice to a starting role names every parameter its default in the same version names, in each version.', $dropped);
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
            foreach ($wordings as $wording) {
                $this->keepWording($entry, $wording);
            }
            if ($places !== null) {
                $this->replacePlaces($entry, $placeRows);
            }

            return true;
        });
    }

    /**
     * Keep one version's wording: a row when it differs from the default, none when it is the default.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  Wording  $wording  The wording, of a version its channels carry.
     */
    private function keepWording(NotificationEntry $entry, Wording $wording): void
    {
        $row = NotificationWording::query()->where('notification_key', $entry->key)->where('version', $wording->version->value)->lockForUpdate()->first();
        $default = $entry->defaultWording($wording->version);
        if ($wording->subject === $default->subject && $wording->body === $default->body) {
            $row?->delete();

            return;
        }
        $row ??= new NotificationWording(['notification_key' => $entry->key, 'version' => $wording->version]);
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
