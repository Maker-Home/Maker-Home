<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\NamedLock;
use App\Contracts\Notifications\TextConsents;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\Channel;
use App\Models\Notifications\NotificationPreference;
use App\Models\People\Person;
use App\Support\Api\StandardRefusals;
use App\Support\Notifications\NotificationEntry;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;

/**
 * What people chose about their notifications (docs/design.md NTF-3): the one writer of
 * `notification_preferences` and the reader the sender's preferences are answered from.
 *
 * A person chooses, for one notification that tells people one by one, the channels they want it on in
 * their order, each one of the notification's own, or none, which switches it off. A notice the person
 * may not switch off is refused an empty choice, so at least one channel stays on (NTF-3). Text is chosen
 * only by a person who may be texted now, since a choice of text without consent would read as one that
 * works and never send (MSG-9). Whatever is chosen, a notice that goes everywhere still does (NTF-9), and
 * one that may not be switched off still goes on its own channels where none chosen works: that is the
 * one decider of channels' to apply ({@see ChannelChoice}), and this only keeps what was chosen.
 */
final readonly class NotificationPreferenceRepository
{
    /** The front of the name of the lock a person's choices are written under, before their row key. */
    private const string LOCK = 'notificationPreference.person.';

    /** How long a write waits for another one for the same person. */
    private const float LOCK_WAIT_SECONDS = 5.0;

    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a choice is written in. Its default connection is asked at each call.
     * @param  NamedLock  $locks  The lock a person's choices are written under.
     * @param  TextConsents  $consents  Whether the person may be texted.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private TextConsents $consents,
    ) {}

    /**
     * The person's choice for one notification; null where they made none, and while the table's
     * migration is pending, so a notice is still sent on its own channels then. Inside a transaction
     * the read runs under a savepoint, so a missing table leaves the transaction around it usable.
     *
     * @param  Person  $person  The person.
     * @param  NotificationEntry  $entry  The notification.
     *
     * @throws QueryException When the read fails for any reason but a pending migration.
     */
    public function choiceOf(Person $person, NotificationEntry $entry): ?NotificationPreference
    {
        $read = static fn (): ?NotificationPreference => NotificationPreference::query()->where('person_id', $person->id)->where('notification_key', $entry->key)->first();
        try {
            return $this->connections->connection()->transactionLevel() > 0 ? $this->connections->connection()->transaction($read) : $read();
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_TABLE) {
                return null;
            }
            throw $exception;
        }
    }

    /**
     * Every choice the person made, by notification key; none while the table's migration is pending, as
     * {@see choiceOf()} answers.
     *
     * @param  Person  $person  The person.
     * @return array<string, NotificationPreference>
     *
     * @throws QueryException When the read fails for any reason but a pending migration.
     */
    public function choicesOf(Person $person): array
    {
        $read = static fn (): Collection => NotificationPreference::query()->where('person_id', $person->id)->get();
        try {
            $rows = $this->connections->connection()->transactionLevel() > 0 ? $this->connections->connection()->transaction($read) : $read();
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_TABLE) {
                return [];
            }
            throw $exception;
        }
        $choices = [];
        foreach ($rows as $choice) {
            $choices[$choice->notification_key] = $choice;
        }

        return $choices;
    }

    /**
     * Record the person's choice for one notification.
     *
     * @param  Person  $person  The person.
     * @param  NotificationEntry  $entry  The notification, one that tells people one by one.
     * @param  list<Channel>  $channels  The channels they want it on, in their order; empty for none.
     * @return NotificationPreference|Refusal The choice as recorded; a refusal with code `channelNeeded`
     *                                        for none, of a notice that may not be switched off;
     *                                        `consentNeeded` for text, by a person who may not be texted
     *                                        now; `invalidArgument`, naming `channels`, for a channel that is
     *                                        not one of the notification's own, or one named twice.
     *
     * @throws \LogicException For a notification to a shared place, which nobody chooses for.
     * @throws \RuntimeException When another write of the person's choices held their lock past the wait.
     */
    public function change(Person $person, NotificationEntry $entry, array $channels): NotificationPreference|Refusal
    {
        $refusal = $this->refusalOf($person, $entry, $channels, 'channels');
        if ($refusal !== null) {
            return $refusal;
        }

        return $this->connections->connection()->transaction(function () use ($person, $entry, $channels): NotificationPreference {
            $this->lock($person);

            return $this->write($person, $entry, $channels);
        });
    }

    /**
     * Record the person's choices for several notifications at once: every one, or none where one is refused,
     * each held to the rules of {@see change()} before anything is written, under the one lock.
     *
     * @param  Person  $person  The person.
     * @param  list<array{0: NotificationEntry, 1: list<Channel>}>  $changes  Each notification, one that tells people one by one, with the channels wanted.
     * @param  string  $field  The input field that holds the changes, which a refusal names with the change's place.
     * @return list<NotificationPreference>|Refusal Each choice as recorded, in the order given; the refusal of the
     *                                              first change {@see change()} refuses, naming
     *                                              `<field>.<place>.channels`.
     *
     * @throws \LogicException For a notification to a shared place, which nobody chooses for.
     * @throws \RuntimeException When another write of the person's choices held their lock past the wait.
     */
    public function changeMany(Person $person, array $changes, string $field): array|Refusal
    {
        foreach ($changes as $at => [$entry, $channels]) {
            $refusal = $this->refusalOf($person, $entry, $channels, "{$field}.{$at}.channels");
            if ($refusal !== null) {
                return $refusal;
            }
        }

        return $this->connections->connection()->transaction(function () use ($person, $changes): array {
            $this->lock($person);

            return array_map(fn (array $change): NotificationPreference => $this->write($person, $change[0], $change[1]), $changes);
        });
    }

    /**
     * Why a choice may not be recorded: a channel not the notification's own or named twice, none for a notice
     * that may not be switched off, or text by a person who may not be texted now; null where it may.
     *
     * @param  Person  $person  The person.
     * @param  NotificationEntry  $entry  The notification.
     * @param  list<Channel>  $channels  The channels wanted, in their order.
     * @param  string  $field  The input field the channels came in, which the refusal names.
     *
     * @throws \LogicException For a notification to a shared place, which nobody chooses for.
     */
    private function refusalOf(Person $person, NotificationEntry $entry, array $channels, string $field): ?Refusal
    {
        if (! $entry->audience->isPersonal()) {
            throw new \LogicException("The notification {$entry->key} is posted to a shared place, and nobody chooses for it.");
        }
        foreach ($channels as $at => $channel) {
            if (! $entry->uses($channel) || array_search($channel, $channels, true) !== $at) {
                return StandardRefusals::invalidArgument([$field => 'Each channel is one this notification goes on, named once: '.implode(', ', array_map(static fn (Channel $own): string => $own->value, $entry->channels)).'.']);
            }
        }
        if ($channels === [] && ! $entry->canBeTurnedOff) {
            return new Refusal(RefusalCode::ChannelNeeded, 'This notification cannot be turned off. Choose at least one way to receive it.', 'The notification may not be switched off, so channels names at least one.', [$field => 'At least one channel stays on.']);
        }
        if (in_array(Channel::Text, $channels, true) && $this->consents->findNumber($person) === null) {
            return new Refusal(RefusalCode::ConsentNeeded, 'Agree to texts at your confirmed number before you choose them.', 'The person holds no consent to texts at a confirmed number.', [$field => 'Texts need consent first.']);
        }

        return null;
    }

    /**
     * Write one choice, under the lock the caller took.
     *
     * @param  Person  $person  The person.
     * @param  NotificationEntry  $entry  The notification.
     * @param  list<Channel>  $channels  The channels wanted, in their order.
     */
    private function write(Person $person, NotificationEntry $entry, array $channels): NotificationPreference
    {
        $choice = $this->choiceOf($person, $entry) ?? new NotificationPreference(['person_id' => $person->id, 'notification_key' => $entry->key]);
        $choice->fill(['channels' => NotificationPreference::written($channels)]);
        if (! $choice->exists || $choice->isDirty()) {
            $choice->save();
        }

        return $choice;
    }

    /**
     * Take the lock a person's choices are written under, until the caller's transaction ends: every write of
     * them takes it, and so does the check of a write's `If-Match` (docs/design.md API-26) before it reads one.
     *
     * @param  Person  $person  The person.
     *
     * @throws \RuntimeException When another write of the person's choices holds it past the wait.
     */
    public function lock(Person $person): void
    {
        if (! $this->locks->acquireForTransaction(self::LOCK.$person->id, self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another write of the person\'s notification choices held its lock.');
        }
    }

    /**
     * Move the choices of a person merged to the person kept (MEM-14): the kept person's own choice of a
     * notification stands, and the merged person's of the same one, which would say a second thing about
     * it, is removed.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    public function moveForMerge(PersonMerge $merge): void
    {
        $kept = $this->choicesOf($merge->to);
        foreach ($this->choicesOf($merge->from) as $key => $choice) {
            if (isset($kept[$key])) {
                $choice->delete();

                continue;
            }
            $choice->person_id = $merge->to->id;
            $choice->save();
        }
    }
}
