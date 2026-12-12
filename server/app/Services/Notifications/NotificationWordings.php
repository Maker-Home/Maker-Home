<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\WordingVersion;
use App\Models\Integrations\PluginRecord;
use App\Models\Notifications\NotificationDestination;
use App\Models\Notifications\NotificationWording;
use App\Support\Api\StandardRefusals;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\TransportDestination;
use App\Support\Notifications\Wording;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * A notification's wording and its destinations, as an admin left them (docs/design.md NTF-1, SLK-5,
 * D201): a row over the default its part declares for each version, the long or the short, that an
 * admin changed, and the destinations a notification to a destination is posted to. Wording is never kept
 * for a channel: a channel carries one of the two versions. Wording set back to the default leaves no
 * row, so a later change to the default reaches it.
 *
 * A notice the system sends to a starting role, the board's among them, oversees the people who may
 * change its wording, so a wording of it keeps every parameter its default in that version names, in
 * each version there is: it can be put in other words and never made to say nothing of the act (D127,
 * NTF-5, R299). One function judges a wording sent, {@see judge()}, for a save and for a preview alike.
 *
 * Two saves of one notification at once are taken one after the other, under a lock named for its key,
 * so the second finds the row the first made. While the migration that keeps wording by version is
 * pending, every wording read is the default and a change waits for the upgrade.
 */
final readonly class NotificationWordings
{
    /** The lock a change of one notification's wording and destinations holds, followed by its key. */
    private const string LOCK_PREFIX = 'notifications.wording:';

    /** How long a change waits for another change of the same notification to end, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a change runs in. Its default connection is asked at each call.
     * @param  MessageTransports  $transports  The transports a destination may be at.
     * @param  NamedLock  $locks  Takes one change of a notification at a time.
     * @param  WordingVersionColumn  $column  Whether the wording is kept by version yet.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private MessageTransports $transports,
        private NamedLock $locks,
        private WordingVersionColumn $column,
    ) {}

    /**
     * The wording in one version its channels carry: the admin's, or the default. The default while the
     * migration that keeps wording by version is pending, since no row is kept by version yet.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  WordingVersion  $version  A version one of its channels carries.
     *
     * @throws \LogicException When none of its channels carries the version.
     */
    public function wordingOf(NotificationEntry $entry, WordingVersion $version): Wording
    {
        $default = $entry->defaultWording($version);
        if (! $this->column->isThere()) {
            return $default;
        }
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
        return $this->wordingsOfEach([$entry])[$entry->key];
    }

    /**
     * The wording of each of some notifications in each version its channels carry, the long first, as
     * {@see wordingsOf()} answers one: the admins' rows of them all read once.
     *
     * @param  list<NotificationEntry>  $entries  The notifications.
     * @return array<string, list<Wording>> By the notification's key.
     */
    public function wordingsOfEach(array $entries): array
    {
        $rows = [];
        if ($entries !== [] && $this->column->isThere()) {
            foreach (NotificationWording::query()->whereIn('notification_key', array_values(array_unique(array_map(static fn (NotificationEntry $entry): string => $entry->key, $entries))))->get() as $row) {
                $rows[$row->notification_key][$row->version->value] ??= $row;
            }
        }
        $wordings = [];
        foreach ($entries as $entry) {
            $wordings[$entry->key] = array_map(static function (WordingVersion $version) use ($entry, $rows): Wording {
                $default = $entry->defaultWording($version);
                $row = $rows[$entry->key][$version->value] ?? null;

                return $row === null ? $default : new Wording($version, $row->subject, $row->body);
            }, $entry->versions());
        }

        return $wordings;
    }

    /**
     * The destinations it is posted to, in the order they were chosen.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @return list<TransportDestination>
     *
     * @throws \LogicException When a destination's transport has no public id, which only a broken row can be.
     */
    public function destinationsOf(NotificationEntry $entry): array
    {
        return $this->destinationsOfEach([$entry])[$entry->key];
    }

    /**
     * The destinations each of some notifications is posted to, in the order they were chosen, as
     * {@see destinationsOf()} answers one: the destinations of them all and their transports read once.
     *
     * @param  list<NotificationEntry>  $entries  The notifications.
     * @return array<string, list<TransportDestination>> By the notification's key.
     *
     * @throws \LogicException When a destination's transport has no public id, which only a broken row can be.
     */
    public function destinationsOfEach(array $entries): array
    {
        $destinations = [];
        foreach ($entries as $entry) {
            $destinations[$entry->key] = [];
        }
        if ($destinations === []) {
            return [];
        }
        $rows = NotificationDestination::query()->whereIn('notification_key', array_keys($destinations))->orderBy('id')->get();
        $pluginIds = PluginRecord::query()->whereKey($rows->pluck('plugin_id')->all())->pluck('public_id', 'id')->all();
        foreach ($rows as $row) {
            $id = PublicId::fromText((string) ($pluginIds[$row->plugin_id] ?? ''));
            if (! $id instanceof PublicId) {
                throw new \LogicException('A destination names its transport.');
            }
            $destinations[$row->notification_key][] = new TransportDestination($id, $row->destination);
        }

        return $destinations;
    }

    /**
     * Judge wording an admin sent for a notification, to save it or to preview it: the one decider of
     * whether it may be sent as the notification's wording.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  list<Wording>  $wordings  The wording sent, each of a version of its own.
     * @param  array<string, string>  $otherProblems  What else the caller found wrong with what was
     *                                                sent, by field, answered with the wording's own.
     * @return true|Refusal A refusal with code `invalidArgument` for wording in a version none of the
     *                      notification's channels carries, naming a parameter it has no value for, or
     *                      with a subject its version does not take, every fault at once, each under the
     *                      field at fault, with the caller's own; `wordingDropsParameter` for wording of
     *                      a notice to a starting role that leaves out a parameter its default in that
     *                      version names.
     */
    public static function judge(NotificationEntry $entry, array $wordings, array $otherProblems = []): true|Refusal
    {
        $problems = [];
        foreach ($wordings as $wording) {
            $problems = [...$problems, ...self::problemsOf($entry, $wording)];
        }
        $problems = [...$problems, ...$otherProblems];
        if ($problems !== []) {
            return StandardRefusals::invalidArgument($problems);
        }
        $dropped = [];
        foreach ($wordings as $wording) {
            $missing = self::droppedParameters($entry, $wording);
            if ($missing !== []) {
                $dropped[self::fieldOf($wording->version).'.body'] = 'A notification to a starting role keeps every value its default names: '.implode(', ', $missing).'.';
            }
        }

        return $dropped === []
            ? true
            : new Refusal(RefusalCode::WordingDropsParameter, 'This notification tells an act that oversees the people who may word it, so its wording keeps every value it names.', 'A wording of a notice to a starting role names every parameter its default in the same version names, in each version.', $dropped);
    }

    /**
     * What is wrong with a wording an admin sent for a notification, by the field of the version it is
     * sent as (`longVersion.subject`, `shortVersion.body`, or the version itself where none of the
     * notification's channels carries it); empty when nothing is. Every fault is named, the subject's
     * and the body's apart: a value the notification does not have is laid at the field that names it.
     * A wording that would leave out a parameter a notice to a starting role keeps is not judged here
     * ({@see droppedParameters()}).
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
        $known = array_keys($entry->samples);
        $faults = ['subject' => [], 'body' => []];
        $subjectProblem = $entry->subjectProblem($wording);
        if ($subjectProblem !== null) {
            $faults['subject'][] = $subjectProblem;
        }
        foreach (['subject' => $wording->subject, 'body' => $wording->body] as $part => $text) {
            $unknown = array_values(array_diff(Wording::parametersIn($text), $known));
            if ($unknown !== []) {
                $faults[$part][] = 'This names a value the notification does not have: '.implode(', ', $unknown).'.';
            }
        }
        $problems = [];
        foreach ($faults as $part => $said) {
            if ($said !== []) {
                $problems["{$field}.{$part}"] = implode(' ', $said);
            }
        }

        return $problems;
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
     * Take the lock a change of one notification holds, until the caller's transaction ends: every change takes
     * it before any row is read, and so does the check of a change's `If-Match` (docs/design.md API-26).
     *
     * @param  NotificationEntry  $entry  The notification.
     * @return bool Whether it was taken within the wait.
     */
    public function lockToChange(NotificationEntry $entry): bool
    {
        return $this->locks->acquireForTransaction(self::LOCK_PREFIX.$entry->key, self::LOCK_WAIT_SECONDS, $this->connections->connection());
    }

    /**
     * Change the wording in the versions sent, and replace the destinations when they are sent.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  list<Wording>  $wordings  The new wording, each of a version of its own; empty to leave it.
     * @param  ?list<TransportDestination>  $destinations  The new destinations, whole; null to leave them.
     * @return true|Refusal A refusal as {@see judge()} answers, `invalidArgument` also for a destination given
     *                      to a notification that tells people (SLK-9); `unknownReference` for a destination at
     *                      a plugin that is not a transport able to post to one; `unavailable` while the
     *                      migration that keeps wording by version is pending, or while another change of
     *                      the notification holds it for longer than the wait.
     *
     * @throws \LogicException When two wordings sent are of one version, which the request prevents.
     */
    public function change(NotificationEntry $entry, array $wordings, ?array $destinations): true|Refusal
    {
        $versions = array_map(static fn (Wording $wording): string => $wording->version->value, $wordings);
        if (count(array_unique($versions)) !== count($versions)) {
            throw new \LogicException('Each version of a wording is sent once.');
        }
        $placeProblems = $destinations !== null && $destinations !== [] && $entry->audience->isPersonal()
            ? ['destinations' => 'A notification to people is never posted to a destination.']
            : [];
        $judged = self::judge($entry, $wordings, $placeProblems);
        if ($judged instanceof Refusal) {
            return $judged;
        }
        if (! $this->column->isThere()) {
            return new Refusal(RefusalCode::Unavailable, 'The wording can be changed once the system\'s upgrade is done. Try again shortly.', 'A migration that keeps the wording by version is still pending.');
        }
        $destinationRows = [];
        foreach ($destinations ?? [] as $index => $destination) {
            $plugin = $this->transports->installed($destination->pluginId);
            if ($plugin?->recordId === null || ! MessageTransports::carries($plugin, Channel::ChatChannel)) {
                return new Refusal(RefusalCode::UnknownReference, 'One of the destinations is at no transport that can post to it.', 'Each destination names an installed message transport that declares it carries chat to a destination.', ["destinations.{$index}.pluginId" => 'No such transport posts to a destination.']);
            }
            $destinationRows[] = ['plugin_id' => $plugin->recordId, 'destination' => $destination->destination];
        }

        return $this->connections->connection()->transaction(function () use ($entry, $wordings, $destinations, $destinationRows): true|Refusal {
            // Before any row is read, so a second change waits and then finds the row the first one made.
            if (! $this->lockToChange($entry)) {
                return new Refusal(RefusalCode::Unavailable, 'Another change of this notification is still being saved. Try again shortly.', 'Another change of the notification held it for longer than the wait.');
            }
            foreach ($wordings as $wording) {
                $this->keepWording($entry, $wording);
            }
            if ($destinations !== null) {
                $this->replaceDestinations($entry, $destinationRows);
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
     * Replace the destinations with the ones given, keeping those that stay.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  list<array{plugin_id: int, destination: string}>  $destinationRows  The destinations, by transport row key.
     */
    private function replaceDestinations(NotificationEntry $entry, array $destinationRows): void
    {
        $wanted = [];
        foreach ($destinationRows as $row) {
            $wanted[$row['plugin_id'].':'.$row['destination']] = $row;
        }
        foreach (NotificationDestination::query()->where('notification_key', $entry->key)->orderBy('id')->lockForUpdate()->get() as $existing) {
            $key = $existing->plugin_id.':'.$existing->destination;
            if (isset($wanted[$key])) {
                unset($wanted[$key]);

                continue;
            }
            $existing->delete();
        }
        foreach ($wanted as $row) {
            (new NotificationDestination(['notification_key' => $entry->key, ...$row]))->save();
        }
    }
}
