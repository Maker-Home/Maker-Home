<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\HookAnnouncer;
use App\Contracts\NamedLock;
use App\Contracts\People\SignInAddresses;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\People\ContactPointKind;
use App\Enums\People\SignInAddressOutcome;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Models\People\SignInAddressCheck;
use App\Support\Audit\RecordGone;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;

/**
 * The sign-in address rule (docs/design.md D124, MEM-20, MEM-21): the one writer of a contact point's
 * sign-in mark.
 *
 * A change first reads the person's row under a lock, so it never writes onto a record that was
 * merged and two changes of one person take turns; then it takes a named lock on the address, ignoring
 * case, for the rest of its transaction, and reads whether another person signs in with it, so two
 * people asking for one address at once cannot both be told it is free; the unique index behind it
 * refuses whatever gets past. The new address becomes a confirmed email point of the person, the one
 * messages go to as well when they have none. The point it replaces loses its sign-in mark and is an
 * ordinary point from then on, which the next edit of the person's details may rewrite or remove; so
 * the change is written as a {@see SignInAddressChange} holding the old address, which the notice to
 * it (MSG-2) and the undo (MEM-21) read, and which ties an ID check to the one change it allowed. The
 * hook of a person's own change names the sign-in session they made it in, which the sign-in part keeps
 * when it ends their others (SEC-21); a change made for them names none.
 */
final readonly class SignInAddressService implements SignInAddresses
{
    /** The lock's name before the address. */
    private const string LOCK_PREFIX = 'people.signInAddress:';

    /** How long a change waits for another change of the same address. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  HookAnnouncer  $hooks  Announces each change.
     * @param  ClockInterface  $clock  When the address was confirmed.
     * @param  NamedLock  $locks  Holds an address while it is given.
     * @param  StandingPeople  $standing  Checks the person still stands, under a lock.
     */
    public function __construct(
        private ConnectionInterface $database,
        private HookAnnouncer $hooks,
        private ClockInterface $clock,
        private NamedLock $locks,
        private StandingPeople $standing,
    ) {}

    /**
     * The person's sign-in address.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function of(Person $person): ?ContactPoint
    {
        return ContactPoint::query()->where('person_id', $person->id)->where('for_sign_in', true)->first();
    }

    /**
     * Whether someone else signs in with an address.
     *
     * @param  string  $address  The address.
     * @param  ?Person  $except  The person asking for it.
     */
    #[\Override]
    public function isTaken(string $address, ?Person $except = null): bool
    {
        $query = ContactPoint::query()->where('for_sign_in', true)->whereRaw('lower(value) = lower(?)', [$address]);
        if ($except !== null) {
            $query->where('person_id', '<>', $except->id);
        }

        return $query->exists();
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
    public function changeOwn(Person $person, string $address, ?PublicId $signInSessionId = null): SignInAddressOutcome
    {
        return $this->database->transaction(fn (): SignInAddressOutcome => $this->change($person, $address, null, $signInSessionId));
    }

    /**
     * Record that a photo ID was seen.
     *
     * @param  Person  $person  The person.
     * @param  string  $idKindSeen  The kind of document.
     * @param  Person  $seenBy  The volunteer.
     *
     * @throws RecordGone When either was merged into another person.
     */
    #[\Override]
    public function recordIdSeen(Person $person, string $idKindSeen, Person $seenBy): SignInAddressCheck
    {
        return $this->database->transaction(function () use ($person, $idKindSeen, $seenBy): SignInAddressCheck {
            $this->standing->hold($person, $seenBy);
            $check = new SignInAddressCheck(['person_id' => $person->id, 'id_kind_seen' => $idKindSeen, 'seen_by_person_id' => $seenBy->id]);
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
    public function changeForAnother(Person $person, string $address, SignInAddressCheck $check): SignInAddressOutcome|Refusal
    {
        if ($check->person_id !== $person->id) {
            throw new \LogicException('A sign-in address is changed for a person only after their own ID was seen.');
        }

        return $this->database->transaction(function () use ($person, $address, $check): SignInAddressOutcome|Refusal {
            $this->standing->hold($person);
            if (SignInAddressChange::query()->where('sign_in_address_check_id', $check->id)->exists()) {
                return new Refusal(
                    RefusalCode::UnknownReference,
                    'That ID check was used for a change already. See the person\'s ID again.',
                    'An ID check allows one change of a sign-in address, and this one has made it.',
                );
            }

            return $this->change($person, $address, $check);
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
    public function releaseForMerge(ContactPoint $released, ContactPoint $chosen, Person $kept): SignInAddressChange
    {
        if ($this->database->transactionLevel() < 1) {
            throw new \LogicException('A sign-in address is released only inside the merge\'s transaction.');
        }
        $released->for_sign_in = false;
        $released->save();

        return $this->record($kept, $released->value, $chosen->value, null);
    }

    /**
     * Make an address the person's sign-in address, inside the caller's transaction.
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The new address.
     * @param  ?SignInAddressCheck  $check  The ID check, for a change made for them; null for their own.
     * @param  ?PublicId  $signInSessionId  The sign-in session the person made their own change in; null
     *                                      for a change made for them, or one made in no session.
     *
     * @throws RecordGone When the person was merged into another.
     * @throws \RuntimeException When another change holds the address for longer than the wait.
     */
    private function change(Person $person, string $address, ?SignInAddressCheck $check, ?PublicId $signInSessionId = null): SignInAddressOutcome
    {
        $this->standing->hold($person);
        if (! $this->locks->takeForTransaction(self::LOCK_PREFIX.mb_strtolower($address), self::LOCK_WAIT_SECONDS, $this->database)) {
            throw new \RuntimeException('Another change of this sign-in address did not finish in time.');
        }
        $old = $this->of($person);
        if ($old !== null && mb_strtolower($old->value) === mb_strtolower($address)) {
            return SignInAddressOutcome::Unchanged;
        }
        if ($this->isTaken($address, $person)) {
            return SignInAddressOutcome::Taken;
        }
        if ($old !== null) {
            $old->for_sign_in = false;
            $old->save();
        }
        $hasMessageEmail = ContactPoint::query()->where('person_id', $person->id)
            ->where('kind', ContactPointKind::Email->value)->where('for_messages', true)->exists();
        $point = ContactPoint::query()->where('person_id', $person->id)->where('kind', ContactPointKind::Email->value)
            ->whereRaw('lower(value) = lower(?)', [$address])->orderBy('id')->first()
            ?? new ContactPoint(['person_id' => $person->id, 'kind' => ContactPointKind::Email, 'for_messages' => false, 'not_working_reason' => null]);
        $point->fill([
            'value' => $address,
            'for_sign_in' => true,
            'confirmed_at' => CarbonImmutable::instance($this->clock->now())->utc(),
            'not_working_reason' => null,
        ]);
        if (! $hasMessageEmail) {
            $point->for_messages = true;
        }
        $point->save();
        $change = $this->record($person, $old?->value, $address, $check);
        $this->hooks->announce(HookName::SignInAddressChanged, [
            'personId' => $person->publicId()->value,
            'contactPointId' => $point->publicId()->value,
            'signInAddressChangeId' => $change->publicId()->value,
            'idCheckId' => $check?->publicId()->value,
            'signInSessionId' => $check === null ? $signInSessionId?->value : null,
        ]);

        return SignInAddressOutcome::Changed;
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
     * Write the record of a change.
     *
     * @param  Person  $person  Whose sign-in address changed.
     * @param  ?string  $previous  The address before; null when they had none.
     * @param  string  $address  The address after.
     * @param  ?SignInAddressCheck  $check  The ID check it was made on, if a volunteer made it.
     */
    private function record(Person $person, ?string $previous, string $address, ?SignInAddressCheck $check): SignInAddressChange
    {
        $change = new SignInAddressChange([
            'person_id' => $person->id,
            'previous_address' => $previous,
            'address' => $address,
            'sign_in_address_check_id' => $check?->id,
        ]);
        $change->save();

        return $change;
    }
}
