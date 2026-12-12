<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\NamedLock;
use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\People\ContactPointType;
use App\Enums\People\SignInAddressResult;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Models\People\SignInAddressCheck;
use App\Models\SignIn\SignInSession;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Services\Permissions\RoleGrantReader;
use App\Support\ActedBy;
use App\Support\Audit\RecordGone;
use App\Support\People\PeopleSettings;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Psr\Clock\ClockInterface;

/**
 * The sign-in address rule (docs/design.md D124, MEM-20, MEM-21): the one writer of a contact point's
 * sign-in mark.
 *
 * A change first reads the person's row under a lock, so it never writes onto a record that was
 * merged and two changes of one person take turns; then it takes a named lock on the address, ignoring
 * case, for the rest of its transaction, and reads whether another person signs in with it, so two
 * people asking for one address at once cannot both be told it is free; the unique index behind it
 * refuses whatever gets past. The new address becomes a confirmed email point of the person. Where
 * their messages went to the old address, they move with it: the mark leaves the old point before the
 * new one takes it, since a person has one point for messages of a type; a separate address for messages
 * is left alone, and so is the import's while its source is in charge of the person (MIG-25). An undo
 * always ends with the messages on the restored address and removes any separate address, whenever it
 * was added, since adding one asks no reauthentication. The point replaced, left with no mark, is
 * removed; so the change is written as a {@see SignInAddressChange} holding the old address, which the
 * notice to it (MSG-2) and the undo (MEM-21) read, and which ties an ID check to the one change it allowed. The
 * record of a person's own change names the sign-in session they made it in, which the sign-in part keeps
 * when it ends their others (SEC-21); a change made for them names none. The hook carries none of it
 * (R89): the sign-in part reads it from the record, and so does its check of whether a session is live.
 *
 * A change made for another person rests on an ID check, which allows one confirmation, of the address
 * the admin asked for, while it is younger than the setting `idCheckSeconds`; every outcome of a
 * confirmation uses it, a change to an address someone else has and one that changes nothing among
 * them. A person who holds a role is changed only on a check made by a holder of the global admin
 * permission, and that is decided here, when the change is asked and again when it is confirmed, so a
 * role given in between, or a merge that moved the check onto a role holder, is caught (MEM-21).
 */
final readonly class SignInAddressService implements SignInAddressRepository
{
    /** How long a change waits for another change of the same address. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  PeopleAnnouncements  $hooks  Announces each change.
     * @param  ClockInterface  $clock  When the address was confirmed.
     * @param  NamedLock  $locks  Holds an address while it is given.
     * @param  StandingPeople  $standing  Checks the person still stands, under a lock.
     * @param  RoleGrantReader  $holdings  Whether the person holds a role now.
     * @param  SettingsReader  $settings  How long an ID check holds.
     * @param  KeyColumns  $keyColumns  Writes who saw the ID: an admin, or an integration key.
     * @param  ResponsiblePerson  $responsible  Whether the one who saw it is the person, or a key's maker is.
     * @param  \Closure(): ContactDetailsOwnership  $charge  Gives, at its first use in a call, whether the import
     *                                                       source is in charge of a person, whose answer reads
     *                                                       their sign-in in turn.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private PeopleAnnouncements $hooks,
        private ClockInterface $clock,
        private NamedLock $locks,
        private StandingPeople $standing,
        private RoleGrantReader $holdings,
        private SettingsReader $settings,
        private KeyColumns $keyColumns,
        private ResponsiblePerson $responsible,
        private \Closure $charge,
    ) {}

    /**
     * The person's sign-in address.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function findForPerson(Person $person): ?ContactPoint
    {
        return ContactPoint::query()->where('person_id', $person->id)->where('for_sign_in', true)->first();
    }

    /**
     * The sign-in address of each of some people.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, ContactPoint> By the people's row keys.
     */
    #[\Override]
    public function getByPerson(array $people): array
    {
        if ($people === []) {
            return [];
        }
        $addresses = [];
        foreach (ContactPoint::query()->whereIn('person_id', array_map(static fn (Person $person): int => $person->id, $people))->where('for_sign_in', true)->orderBy('id')->get() as $point) {
            $addresses[$point->person_id] ??= $point;
        }

        return $addresses;
    }

    /**
     * Whether someone else signs in with an address.
     *
     * @param  string  $address  The address.
     * @param  ?Person  $except  The person asking for it.
     */
    #[\Override]
    public function isSignInAddressTaken(string $address, ?Person $except = null): bool
    {
        return $this->signingInWith($address, $except)->exists();
    }

    /**
     * The person who signs in with an address, other than the one given.
     *
     * @param  string  $address  The address.
     * @param  ?Person  $except  A person not to answer.
     */
    #[\Override]
    public function findHolder(string $address, ?Person $except = null): ?Person
    {
        $key = $this->signingInWith($address, $except)->orderBy('id')->value('person_id');

        return is_int($key) ? Person::query()->whereKey($key)->first() : null;
    }

    /**
     * The sign-in addresses that are an address, ignoring case, of anyone but the one given.
     *
     * @param  string  $address  The address.
     * @param  ?Person  $except  A person left out.
     * @return Builder<ContactPoint>
     */
    private function signingInWith(string $address, ?Person $except): Builder
    {
        $query = ContactPoint::query()->where('for_sign_in', true)->whereRaw('lower(value) = lower(?)', [$address]);
        if ($except !== null) {
            $query->where('person_id', '<>', $except->id);
        }

        return $query;
    }

    /**
     * Change the person's own sign-in address.
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The new address.
     * @param  ?PublicId  $signInSessionId  The sign-in session the person made the change in; null for none.
     *
     * @throws RecordGone When the person was merged into another.
     */
    #[\Override]
    public function changeOwnAddress(Person $person, string $address, ?PublicId $signInSessionId = null): SignInAddressResult
    {
        return $this->connections->connection()->transaction(fn (): SignInAddressResult => $this->change($person, $address, null, $signInSessionId));
    }

    /**
     * Give a person with no sign-in their first sign-in address, not yet confirmed.
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The address.
     *
     * @throws RecordGone When the person was merged into another.
     * @throws \LogicException When the person has a sign-in address already.
     */
    #[\Override]
    public function setFirstAddress(Person $person, string $address): SignInAddressResult
    {
        return $this->connections->connection()->transaction(function () use ($person, $address): SignInAddressResult {
            if ($this->findForPerson($person) !== null) {
                throw new \LogicException('Only a person with no sign-in address is given a first one.');
            }

            return $this->change($person, $address, null, confirms: false);
        });
    }

    /**
     * Give or replace the sign-in address of a person whose address nobody confirmed.
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The address typed.
     *
     * @throws RecordGone When the person was merged into another.
     */
    #[\Override]
    public function setUnconfirmedAddress(Person $person, string $address): SignInAddressResult
    {
        return $this->connections->connection()->transaction(function () use ($person, $address): SignInAddressResult {
            if ($this->findForPerson($person)?->confirmed_at !== null) {
                throw new \LogicException('Only a person whose sign-in address nobody confirmed is given one so.');
            }

            return $this->change($person, $address, null, confirms: false);
        });
    }

    /**
     * Mark a person's sign-in address confirmed, where it is still the address given.
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The address the link was sent to, ignoring case.
     *
     * @throws RecordGone When the person was merged into another.
     */
    #[\Override]
    public function confirm(Person $person, string $address): bool
    {
        return $this->connections->connection()->transaction(function () use ($person, $address): bool {
            $this->standing->hold($person);
            $point = ContactPoint::query()->where('person_id', $person->id)->where('for_sign_in', true)->lockForUpdate()->first();
            if ($point === null || mb_strtolower($point->value) !== mb_strtolower($address)) {
                return false;
            }
            if ($point->confirmed_at === null) {
                $point->confirmed_at = CarbonImmutable::instance($this->clock->now())->utc();
                $point->save();
            }

            return true;
        });
    }

    /**
     * Undo a person's own change, putting back the address it replaced.
     *
     * @param  Person  $person  The person.
     * @param  SignInAddressChange  $change  Their change to undo.
     *
     * @throws RecordGone When the person was merged into another.
     */
    #[\Override]
    public function undoOwnChange(Person $person, SignInAddressChange $change): SignInAddressResult|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($person, $change): SignInAddressResult|Refusal {
            $this->standing->hold($person);
            $latest = SignInAddressChange::query()->where('person_id', $person->id)->orderByDesc('created_at')->orderByDesc('id')->lockForUpdate()->first();
            $previous = $change->previous_address;
            if ($latest === null || $latest->id !== $change->id || $change->sign_in_address_check_id !== null
                || $change->undoes_sign_in_address_change_id !== null || $previous === null || ! $change->ends_other_sessions) {
                return new Refusal(RefusalCode::UnknownReference, 'That change can no longer be undone.', 'Only a person\'s own latest change of sign-in address, which replaced one, is undone.');
            }

            return $this->change($person, $previous, null, null, $change);
        });
    }

    /**
     * Whether an admin may change a person's sign-in address.
     *
     * @param  Person  $person  The person.
     * @param  bool  $bySystemAdmin  Whether the admin holds the global admin permission.
     */
    #[\Override]
    public function checkChangeForAnother(Person $person, bool $bySystemAdmin): ?Refusal
    {
        if ($bySystemAdmin || ! $this->holdings->of($person->id)->holdsAnySource()) {
            return null;
        }

        return new Refusal(
            RefusalCode::RoleHolder,
            'This person has admin permissions, so a system admin changes their sign-in address.',
            'The person holds a permission through a role or a certification, and the change then needs system.globalAdmin as well (MEM-21).',
        );
    }

    /**
     * Record that a photo ID was seen, unless the admin who saw it is the person: nobody changes their
     * own sign-in address this way, which would tell their old address nothing and leave no undo, and an
     * integration key never changes its maker's, since it acts within its maker's authority.
     *
     * @param  Person  $person  The person.
     * @param  string  $idTypeSeen  The type of document.
     * @param  ActedBy  $seenBy  The admin, or the integration key that records the check.
     * @param  string  $newAddress  The address the check allows.
     * @param  bool  $bySystemAdmin  Whether the admin holds the global admin permission.
     *
     * @throws RecordGone When either was merged into another person.
     */
    #[\Override]
    public function recordIdCheck(Person $person, string $idTypeSeen, ActedBy $seenBy, string $newAddress, bool $bySystemAdmin): SignInAddressCheck|Refusal
    {
        if ($this->responsible->is($seenBy, $person->id)) {
            return new Refusal(
                RefusalCode::OwnRecord,
                'You change your own sign-in address on your security page, where the address you have now is told and can undo it.',
                'The path names the caller\'s own record. A person changes their own sign-in address on the sign-in pages\' security page, which tells the old address and offers the undo (MEM-21, D119).',
            );
        }

        return $this->connections->connection()->transaction(function () use ($person, $idTypeSeen, $seenBy, $newAddress, $bySystemAdmin): SignInAddressCheck {
            $this->standing->hold($person, ...($seenBy->person === null ? [] : [$seenBy->person]));
            $check = new SignInAddressCheck([
                'person_id' => $person->id,
                'id_type_seen' => $idTypeSeen,
                ...$this->keyColumns->columns($seenBy, 'sign_in_address_checks', 'seen'),
                'new_address' => $newAddress,
                'by_system_admin' => $bySystemAdmin,
                'used_at' => null,
            ]);
            $check->save();

            return $check;
        });
    }

    /**
     * Change a sign-in address for another person.
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The new address.
     * @param  SignInAddressCheck  $check  The ID check made for them.
     *
     * @throws \LogicException When the check is of another person.
     * @throws RecordGone When the person was merged into another.
     */
    #[\Override]
    public function changeAddressForAnother(Person $person, string $address, SignInAddressCheck $check): SignInAddressResult|Refusal
    {
        if ($check->person_id !== $person->id) {
            throw new \LogicException('A sign-in address is changed for a person only after their own ID was seen.');
        }

        return $this->connections->connection()->transaction(function () use ($person, $address, $check): SignInAddressResult|Refusal {
            $this->standing->hold($person);
            $stored = SignInAddressCheck::query()->whereKey($check->id)->lockForUpdate()->first();
            if ($stored === null || $stored->used_at !== null || SignInAddressChange::query()->where('sign_in_address_check_id', $check->id)->exists()) {
                return $this->checkRefused('An ID check allows one change of a sign-in address, and this one has been used.');
            }
            $oldest = CarbonImmutable::instance($this->clock->now())->subSeconds($this->settings->integer(PeopleSettings::ID_CHECK_SECONDS));
            if ($stored->created_at->lessThan($oldest)) {
                return $this->checkRefused('The ID check is older than the setting idCheckSeconds allows.');
            }
            if ($stored->new_address === null || mb_strtolower($stored->new_address) !== mb_strtolower($address)) {
                return $this->checkRefused('The ID check was made for another address.');
            }
            $roleHolder = $this->checkChangeForAnother($person, $stored->by_system_admin === true);
            if ($roleHolder !== null) {
                return $roleHolder;
            }
            $stored->used_at = CarbonImmutable::instance($this->clock->now())->utc();
            $stored->save();

            return $this->change($person, $address, $stored);
        });
    }

    /**
     * Take the sign-in mark off one of two people's points when a merge keeps the other's, and record
     * the change for the person kept.
     *
     * @param  ContactPoint  $released  The point that stops being a sign-in address.
     * @param  ContactPoint  $chosen  The sign-in address the merge keeps.
     * @param  Person  $kept  The person kept.
     *
     * @throws \LogicException When no transaction is open.
     */
    #[\Override]
    public function releaseAddressForMerge(ContactPoint $released, ContactPoint $chosen, Person $kept): SignInAddressChange
    {
        if ($this->connections->connection()->transactionLevel() < 1) {
            throw new \LogicException('A sign-in address is released only inside the merge\'s transaction.');
        }
        $released->for_sign_in = false;
        $released->save();

        return $this->record($kept, $released->value, $chosen->value, null, null, false, null);
    }

    /**
     * Make an address the person's sign-in address, inside the caller's transaction.
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The new address.
     * @param  ?SignInAddressCheck  $check  The ID check, for a change made for them; null for their own.
     * @param  ?PublicId  $signInSessionId  The sign-in session the person made their own change in; null
     *                                      for a change made for them, or one made in no session.
     * @param  ?SignInAddressChange  $undoes  The change this one undoes, for an undo.
     * @param  bool  $confirms  Whether the address counts as confirmed now; false for a first address
     *                          given to a person made from what they typed, nobody having shown yet that they receive at it.
     *
     * @throws RecordGone When the person was merged into another.
     * @throws \RuntimeException When another change holds the address for longer than the wait.
     */
    private function change(Person $person, string $address, ?SignInAddressCheck $check, ?PublicId $signInSessionId = null, ?SignInAddressChange $undoes = null, bool $confirms = true): SignInAddressResult
    {
        $this->standing->hold($person);
        if (! $this->locks->acquireForTransaction(self::LOCK_PREFIX.mb_strtolower($address), self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
            throw new \RuntimeException('Another change of this sign-in address did not finish in time.');
        }
        $old = $this->findForPerson($person);
        if ($old !== null && mb_strtolower($old->value) === mb_strtolower($address)) {
            return SignInAddressResult::Unchanged;
        }
        $taken = $this->isSignInAddressTaken($address, $person);
        if ($taken && $confirms) {
            return SignInAddressResult::Taken;
        }
        $message = $this->messagePoint($person);
        if ($message !== null && $message->id === $old?->id) {
            $message = $old;
        }
        $moves = $undoes !== null || $this->messagesFollow($person, $old, $message);
        if ($old !== null && ! $taken) {
            $old->for_sign_in = false;
            $old->save();
        }
        $point = ContactPoint::query()->where('person_id', $person->id)->where('type', ContactPointType::Email->value)
            ->whereRaw('lower(value) = lower(?)', [$address])->orderBy('id')->first()
            ?? new ContactPoint(['person_id' => $person->id, 'type' => ContactPointType::Email, 'for_messages' => false, 'not_working_reason' => null]);
        if ($taken) {
            return $this->keepForMessages($person, $point, $address, $message !== null);
        }
        $emailChanged = $moves && ($message === null || $message->id !== $point->id);
        $removed = false;
        if ($emailChanged && $message !== null) {
            // The mark leaves its point before the new one takes it: a person has one point for messages.
            $message->for_messages = false;
            $message->save();
            if ($message !== $old) {
                $message->delete();
                $removed = true;
            }
        }
        $point->fill([
            'value' => $address,
            'for_sign_in' => true,
            'not_working_reason' => null,
        ]);
        if ($confirms) {
            $point->confirmed_at = CarbonImmutable::instance($this->clock->now())->utc();
        } elseif (! $point->exists) {
            $point->confirmed_at = null;
        }
        if ($moves) {
            $point->for_messages = true;
        }
        $point->save();
        if ($old !== null && ! $old->for_sign_in && ! $old->for_messages) {
            $old->delete();
            $removed = true;
        }
        if ($removed) {
            // A removed point names its person no longer, and what follows a change must still hear of them.
            $person->touch();
        }
        $session = $check === null && $signInSessionId !== null
            ? SignInSession::query()->where('public_id', $signInSessionId->value)->where('person_id', $person->id)->value('id')
            : null;
        // A first sign-in address replaces none, so no browser could be signed in with the one before.
        $change = $this->record($person, $old?->value, $address, $check, is_int($session) ? $session : null, $old !== null, $undoes);
        $this->hooks->signInAddressChanged($person, $point, $change, $check, $emailChanged);

        return SignInAddressResult::Changed;
    }

    /**
     * Whether a change of the person's sign-in address would send their messages to the new address too.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function isMessageEmailFollowing(Person $person): bool
    {
        return $this->messagesFollow($person, $this->findForPerson($person), $this->messagePoint($person));
    }

    /**
     * Whether the messages follow a change of the sign-in address: they go to it and the import source
     * is not in charge of the person, or they go nowhere yet.
     *
     * @param  Person  $person  The person.
     * @param  ?ContactPoint  $signIn  Their sign-in address now; null for none.
     * @param  ?ContactPoint  $message  Their point marked for messages; null for none.
     */
    private function messagesFollow(Person $person, ?ContactPoint $signIn, ?ContactPoint $message): bool
    {
        if ($message === null) {
            return true;
        }

        return $signIn !== null && $message->id === $signIn->id && ! ($this->charge)()->isManagedExternally($person);
    }

    /**
     * The person's email point marked for messages, confirmed or not.
     *
     * @param  Person  $person  The person.
     */
    private function messagePoint(Person $person): ?ContactPoint
    {
        return ContactPoint::query()->where('person_id', $person->id)->where('type', ContactPointType::Email->value)->where('for_messages', true)->first();
    }

    /**
     * Keep an address typed for a person that another person signs in with as an ordinary email point of
     * theirs, the one messages go to where they have none, as joining leaves it, and announce it. A first or
     * unconfirmed address given so does the same reads as one that is free and writes a point and an
     * announcement as that does, so neither the answer nor the time it takes tells who else is on file
     * (SEC-16).
     *
     * @param  Person  $person  The person, held.
     * @param  ContactPoint  $point  Their email point of the address, or a new one.
     * @param  string  $address  The address typed.
     * @param  bool  $hasMessageEmail  Whether they have an email point messages go to.
     */
    private function keepForMessages(Person $person, ContactPoint $point, string $address, bool $hasMessageEmail): SignInAddressResult
    {
        $point->value = $address;
        if (! $point->exists) {
            $point->for_sign_in = false;
            $point->confirmed_at = null;
        }
        if (! $hasMessageEmail) {
            $point->for_messages = true;
        }
        if ($point->isDirty()) {
            $point->save();
            $this->hooks->updated($person, ['contactPoints']);
        }

        return SignInAddressResult::Taken;
    }

    /**
     * The refusal of an ID check that allows no change now.
     *
     * @param  string  $devMessage  Why, for the developer.
     */
    private function checkRefused(string $devMessage): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, 'That ID check no longer allows this change. See the person\'s ID again.', $devMessage);
    }

    /**
     * A change by public id.
     *
     * @param  string  $publicId  The id.
     */
    #[\Override]
    public function findChange(string $publicId): ?SignInAddressChange
    {
        if (PublicId::fromText($publicId) instanceof Refusal) {
            return null;
        }

        return SignInAddressChange::query()->where('public_id', $publicId)->first();
    }

    /**
     * The person's latest change that ends their other browsers' sessions.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function findLatestChangeEndingSessions(Person $person): ?SignInAddressChange
    {
        return SignInAddressChange::query()->where('person_id', $person->id)->where('ends_other_sessions', true)
            ->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /**
     * The person's latest change of their sign-in address of any type.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function findLatestChange(Person $person): ?SignInAddressChange
    {
        return SignInAddressChange::query()->where('person_id', $person->id)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /**
     * Write the record of a change.
     *
     * @param  Person  $person  Whose sign-in address changed.
     * @param  ?string  $previous  The address before; null when they had none.
     * @param  string  $address  The address after.
     * @param  ?SignInAddressCheck  $check  The ID check it was made on, if an admin made it.
     * @param  ?int  $sessionKey  The row key of the sign-in session the person made it in, if they did.
     * @param  bool  $endsOtherSessions  Whether it ends the person's other browsers' sessions.
     * @param  ?SignInAddressChange  $undoes  The change it undoes, for an undo.
     */
    private function record(Person $person, ?string $previous, string $address, ?SignInAddressCheck $check, ?int $sessionKey, bool $endsOtherSessions, ?SignInAddressChange $undoes): SignInAddressChange
    {
        $change = new SignInAddressChange([
            'person_id' => $person->id,
            'previous_address' => $previous,
            'address' => $address,
            'sign_in_address_check_id' => $check?->id,
            'sign_in_session_id' => $sessionKey,
            'ends_other_sessions' => $endsOtherSessions,
            'undoes_sign_in_address_change_id' => $undoes?->id,
        ]);
        $change->save();

        return $change;
    }
}
