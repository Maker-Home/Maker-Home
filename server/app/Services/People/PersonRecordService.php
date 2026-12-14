<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\People\ContactPointType;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Support\Api\RequestMemo;
use App\Support\Api\StandardRefusals;
use App\Support\Audit\RecordGone;
use App\Support\People\EmergencyContact;
use App\Support\People\NewPerson;
use App\Support\People\PostalAddress;
use App\Support\People\UpdateDetailsRequest;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Psr\Clock\ClockInterface;

/**
 * People's records (docs/design.md MEM-1, MEM-13): the one place a person is made, found and changed,
 * and the one place the contact points that messages go to are kept.
 *
 * A person has at most one email address and one phone number that messages go to. Changing one to an
 * address the person already has another point for moves the mark to that point, so a sign-in address
 * is also where messages go when the person says so; a point that is the sign-in address is never
 * removed or rewritten here, only no longer used for messages. For a person who signs in, an email
 * address of their own for messages is a separate one: until it is confirmed their messages still go
 * to the sign-in address, and removing it puts them back there (MEM-21). Changing an address in place clears its confirmation
 * and its reason for not working, which belonged to the old address. An address typed here is
 * confirmed when its owner presses the link the sign-in pages send it, and a phone number when its owner
 * types back the code texted to it; one an import brought counts as
 * confirmed as it is written. Every change first takes the
 * person's row under a lock and reads it again: a person merged into another is not written to
 * ({@see RecordGone}), two changes of one person's points take turns, so neither breaks the
 * one-point-for-messages index, and what is compared and answered is what is stored, never a copy
 * loaded before another change committed.
 * Each change is announced once, naming the person's fields that changed as the API names them.
 */
final readonly class PersonRecordService implements PersonRepository
{
    /** @var list<string> The person's columns that hold the postal address, the API's `postalAddress`. */
    private const array POSTAL_COLUMNS = ['postal_line_1', 'postal_line_2', 'postal_line_3', 'postal_city', 'postal_region', 'postal_code', 'postal_country'];

    /** The words of a refusal of what keeps the reason before the update that adds its column. */
    private const string UPDATE_PENDING = 'You can\'t change a legal name accepted at an ID check until the update finishes.';

    /** @var list<string> The person's columns that hold the emergency contact, the API's `emergencyContact`. */
    private const array EMERGENCY_CONTACT_COLUMNS = ['emergency_contact_name', 'emergency_contact_phone', 'emergency_contact_relationship'];

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every write runs in. Its default connection is asked at each call.
     * @param  PeopleAnnouncements  $hooks  Announces each change.
     * @param  UnmergedPeople  $standing  Checks the person changed still stands, under a lock.
     * @param  ClockInterface  $clock  When an address is confirmed.
     * @param  LegalNameLocks  $locks  Whether a legal name is locked.
     * @param  LegalNameChangeReasonColumn  $reasonColumn  Whether a person keeps why their legal name changed yet.
     * @param  StatedAgeColumn  $statedAgeColumn  Whether a person keeps the age they stated yet.
     * @param  RequestMemo  $memo  Keeps each person found by public id for a request that only reads, so its several steps read them once.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private PeopleAnnouncements $hooks,
        private UnmergedPeople $standing,
        private ClockInterface $clock,
        private LegalNameLocks $locks,
        private LegalNameChangeReasonColumn $reasonColumn,
        private StatedAgeColumn $statedAgeColumn,
        private RequestMemo $memo,
    ) {}

    /**
     * Make a person with no sign-in.
     *
     * @param  NewPerson  $details  What the record starts with.
     */
    #[\Override]
    public function create(NewPerson $details): Person
    {
        return $this->connections->connection()->transaction(function () use ($details): Person {
            $person = new Person(['date_of_birth' => $details->dateOfBirth?->format('Y-m-d')]);
            $person->setAttribute('use_gravatar', $details->useGravatar);
            if ($details->statedAge !== null) {
                $person->setAttribute('stated_age', $details->statedAge->value);
            }
            $this->fillNames($person, $details->legalName, $details->displayName, null);
            $this->fillPostalAddress($person, $details->postalAddress);
            $this->fillEmergencyContact($person, $details->emergencyContact);
            $person->save();
            $fields = PeopleAnnouncements::changedFields([], $person->getAttributes());
            if ($details->email !== null) {
                $this->setMessagePoint($person, ContactPointType::Email, $details->email, $details->emailConfirmed);
                $fields[] = 'email';
            }
            if ($details->phone !== null) {
                $this->setMessagePoint($person, ContactPointType::Phone, $details->phone);
                $fields[] = 'phone';
            }
            $this->hooks->created($person, $fields);

            return $person;
        });
    }

    /**
     * A person who stands, by public id.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    #[\Override]
    public function find(string $publicId): ?Person
    {
        if (PublicId::fromText($publicId) instanceof Refusal) {
            return null;
        }
        $read = static fn (): ?Person => Person::query()->where('public_id', $publicId)->whereNull('merged_into_person_id')->first();
        $person = $this->memo->one(self::class.'::find', $publicId, $read);
        // A record a step changed and did not save is never answered to the next: it is read again.
        if ($person !== null && $person->isDirty()) {
            $person = $read();
            $this->memo->put(self::class.'::find', $publicId, $person);
        }

        return $person;
    }

    /**
     * The ids of every record merged into a person.
     *
     * @param  string  $publicId  The kept person's id.
     * @return list<string>
     */
    #[\Override]
    public function getMergedIds(string $publicId): array
    {
        $person = $this->find($publicId);
        if ($person === null) {
            return [];
        }

        return array_values(array_map('strval', Person::query()->where('merged_into_person_id', $person->id)->orderBy('id')->pluck('public_id')->all()));
    }

    /**
     * The person each merged id leads to.
     *
     * @param  list<string>  $publicIds  The ids.
     * @return array<string, string>
     */
    #[\Override]
    public function resolveMergedIds(array $publicIds): array
    {
        $ids = array_values(array_filter($publicIds, static fn (string $id): bool => ! PublicId::fromText($id) instanceof Refusal));
        if ($ids === []) {
            return [];
        }
        $kept = [];
        foreach (Person::query()->whereIn('public_id', $ids)->whereNotNull('merged_into_person_id')->get() as $merged) {
            $leads = $merged;
            while ($leads !== null && $leads->merged_into_person_id !== null) {
                $leads = Person::query()->whereKey($leads->merged_into_person_id)->first();
            }
            if ($leads !== null) {
                $kept[$merged->public_id] = $leads->public_id;
            }
        }

        return $kept;
    }

    /**
     * Change the details sent.
     *
     * @param  Person  $person  The person.
     * @param  UpdateDetailsRequest  $change  What to change.
     * @return Person|Refusal A refusal with code `legalNameLocked` for a change of a locked legal name;
     *                        `dateOfBirthOnRecord` for an age saved beside a date of birth, asked of the
     *                        row as held; `unavailable` for an age saved while its migration is pending.
     *
     * @throws RecordGone When the person was merged into another.
     */
    #[\Override]
    public function updateDetails(Person $person, UpdateDetailsRequest $change): Person|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($person, $change): Person|Refusal {
            $this->standing->hold($person);
            $person->refresh();
            if ($this->changesLockedName($person, $change->legalName)) {
                return LegalNameLocks::changeRefused();
            }
            if ($change->changesStatedAge) {
                $refused = $this->statedAgeRefusal($person);
                if ($refused !== null) {
                    return $refused;
                }
                $person->setAttribute('stated_age', $change->statedAge?->value);
            }
            $changed = $this->fillNames($person, $change->legalName, $change->displayName, null);
            if ($change->changesEmail && $this->setMessageEmail($person, $change->email, $change->emailConfirmed)) {
                $changed[] = 'email';
            }
            if ($change->changesPhone && $this->setMessagePoint($person, ContactPointType::Phone, $change->phone)) {
                $changed[] = 'phone';
            }
            if ($change->changesPostalAddress) {
                $this->fillPostalAddress($person, $change->postalAddress);
                if ($person->isDirty(self::POSTAL_COLUMNS)) {
                    $changed[] = 'postalAddress';
                }
            }
            if ($change->changesEmergencyContact) {
                $this->fillEmergencyContact($person, $change->emergencyContact);
                if ($person->isDirty(self::EMERGENCY_CONTACT_COLUMNS)) {
                    $changed[] = 'emergencyContact';
                }
            }
            if ($person->isDirty('stated_age')) {
                $changed[] = 'statedAge';
            }
            if ($change->useGravatar !== null) {
                $person->setAttribute('use_gravatar', $change->useGravatar);
                if ($person->isDirty('use_gravatar')) {
                    $changed[] = 'useGravatar';
                }
            }
            if ($person->isDirty()) {
                $person->save();
            }
            $this->hooks->updated($person, $changed);

            return $person;
        });
    }

    /**
     * Why no age may be saved on a person, if none may: a date of birth is on record, from which the age
     * is worked out (AGE-1), or the column that keeps it is not there yet.
     *
     * @param  Person  $person  The person, as stored and held.
     */
    private function statedAgeRefusal(Person $person): ?Refusal
    {
        if (! $this->statedAgeColumn->isThere()) {
            return new Refusal(RefusalCode::Unavailable, 'You can\'t save a person\'s age yet. Please try again later.', 'The migration that adds people.stated_age is pending.');
        }
        if ($person->date_of_birth !== null) {
            return new Refusal(RefusalCode::DateOfBirthOnRecord, "{$person->display_name}'s date of birth is on record, so their age is worked out from it.", 'A date of birth is on record, and no age is saved beside it.', ['statedAge' => 'The date of birth is on record.']);
        }

        return null;
    }

    /**
     * Mark the address a person's messages go to as confirmed.
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The address the link was sent to, ignoring case.
     *
     * @throws RecordGone When the person was merged into another.
     */
    #[\Override]
    public function confirmEmail(Person $person, string $address): bool
    {
        return $this->connections->connection()->transaction(function () use ($person, $address): bool {
            $this->standing->hold($person);
            $point = $this->messagePoint($person, ContactPointType::Email);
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
     * Mark the phone number a person's messages go to as confirmed.
     *
     * @param  Person  $person  The person.
     * @param  string  $number  The number as it is on record, compared exactly.
     *
     * @throws RecordGone When the person was merged into another.
     */
    #[\Override]
    public function confirmPhone(Person $person, string $number): bool
    {
        return $this->connections->connection()->transaction(function () use ($person, $number): bool {
            $this->standing->hold($person);
            $point = $this->messagePoint($person, ContactPointType::Phone);
            if ($point === null || $point->value !== $number) {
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
     * Set a person's legal name, with no reason. The display name follows it while the two were the same.
     * Whether the name is locked is read under the person's lock, so a check recorded meanwhile is seen.
     *
     * @param  Person  $person  The person.
     * @param  string  $legalName  The legal name.
     * @return Person|Refusal A refusal with code `legalNameLocked` for a change of a locked legal name.
     *
     * @throws RecordGone When the person was merged into another.
     */
    #[\Override]
    public function setLegalName(Person $person, string $legalName): Person|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($person, $legalName): Person|Refusal {
            $this->standing->hold($person);
            $person->refresh();
            if ($this->changesLockedName($person, $legalName)) {
                return LegalNameLocks::changeRefused();
            }

            return $this->writeLegalName($person, $legalName, null);
        });
    }

    /**
     * Correct a person's legal name, with the reason given. Every refusal is decided under the person's
     * lock, so a check recorded meanwhile is seen.
     *
     * @param  Person  $person  The person.
     * @param  string  $legalName  The legal name.
     * @param  ?string  $reason  Why it changes; null for none.
     * @param  ?PublicId  $by  The person answerable for the correction: the person correcting it, or the maker of the integration key that does; null for none.
     * @return Person|Refusal A refusal with code `ownRecord` or `invalidArgument`.
     *
     * @throws RecordGone When the person was merged into another.
     */
    #[\Override]
    public function correctLegalName(Person $person, string $legalName, ?string $reason, ?PublicId $by): Person|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($person, $legalName, $reason, $by): Person|Refusal {
            $this->standing->hold($person);
            $person->refresh();
            $kept = $this->reasonColumn->isThere();
            if ($reason !== null && ! $kept) {
                return StandardRefusals::invalidArgument(['reason' => self::UPDATE_PENDING]);
            }
            if ($this->changesLockedName($person, $legalName)) {
                if ($by?->equals($person->publicId()) === true) {
                    return new Refusal(RefusalCode::OwnRecord, 'You can\'t change your own legal name after your ID check. Another admin can.', 'An ID check accepted the caller\'s own legal name, and nobody changes their own once it has (MEM-13).');
                }
                if (! $kept) {
                    return StandardRefusals::invalidArgument(['legalName' => self::UPDATE_PENDING]);
                }
                if ($reason === null) {
                    return StandardRefusals::invalidArgument(['reason' => 'Say why the legal name changes.']);
                }
            }

            return $this->writeLegalName($person, $legalName, $reason);
        });
    }

    /**
     * Write a legal name on a person held and read again, with its reason, and announce it where anything
     * changed.
     *
     * @param  Person  $person  The person, held.
     * @param  string  $legalName  The legal name.
     * @param  ?string  $reason  Why it changes; null for none.
     */
    private function writeLegalName(Person $person, string $legalName, ?string $reason): Person
    {
        $changed = $this->fillNames($person, $legalName, null, $reason);
        if ($person->isDirty()) {
            $person->save();
            $this->hooks->updated($person, $changed);
        }

        return $person;
    }

    /**
     * Correct or remove a person's date of birth.
     *
     * @param  Person  $person  The person.
     * @param  ?\DateTimeImmutable  $dateOfBirth  The day; null removes it.
     *
     * @throws RecordGone When the person was merged into another.
     */
    #[\Override]
    public function correctDateOfBirth(Person $person, ?\DateTimeImmutable $dateOfBirth): Person
    {
        return $this->correct($person, 'date_of_birth', 'dateOfBirth', $dateOfBirth?->format('Y-m-d'));
    }

    /**
     * Write a date of birth the person gave, where none is held.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $dateOfBirth  The day.
     *
     * @throws RecordGone When the person was merged into another.
     */
    #[\Override]
    public function setDateOfBirth(Person $person, \DateTimeImmutable $dateOfBirth): bool
    {
        return $this->connections->connection()->transaction(function () use ($person, $dateOfBirth): bool {
            $this->standing->hold($person);
            $person->refresh();
            if ($person->date_of_birth !== null) {
                return false;
            }
            $person->setAttribute('date_of_birth', $dateOfBirth->format('Y-m-d'));
            $person->save();
            $this->hooks->updated($person, ['dateOfBirth']);

            return true;
        });
    }

    /**
     * Write the date of birth a person gives on their own record, once.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $dateOfBirth  The day they give.
     * @param  \Closure(Person): ?Refusal  $check  The refusal the day is given under, asked of the held record; null for none.
     *
     * @throws RecordGone When the person was merged into another.
     */
    #[\Override]
    public function setOwnDateOfBirth(Person $person, \DateTimeImmutable $dateOfBirth, \Closure $check): Person|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($person, $dateOfBirth, $check): Person|Refusal {
            $this->standing->hold($person);
            $person->refresh();
            if ($person->date_of_birth !== null) {
                return $person->date_of_birth === $dateOfBirth->format('Y-m-d') ? $person : new Refusal(
                    RefusalCode::OwnRecord,
                    'You can\'t change your own date of birth once it is on record. An admin can correct it.',
                    'A date of birth is on record, and only another person who holds members.dateOfBirth.edit corrects it (PRM-10).',
                    ['dateOfBirth' => 'Your date of birth is on record.'],
                );
            }
            $refusal = $check($person);
            if ($refusal instanceof Refusal) {
                return $refusal;
            }
            $this->setDateOfBirth($person, $dateOfBirth);

            return $person;
        });
    }

    /**
     * Every way to reach the person.
     *
     * @param  Person  $person  The person.
     * @return list<ContactPoint>
     */
    #[\Override]
    public function getContactPoints(Person $person): array
    {
        return $this->getContactPointsByPerson([$person])[$person->id] ?? [];
    }

    /**
     * Every way to reach each of some people, oldest first.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, list<ContactPoint>> By the people's row keys; a person with none is not there.
     */
    #[\Override]
    public function getContactPointsByPerson(array $people): array
    {
        if ($people === []) {
            return [];
        }
        $points = [];
        foreach (ContactPoint::query()->whereIn('person_id', array_values(array_unique(array_map(static fn (Person $person): int => $person->id, $people))))->orderBy('id')->get() as $point) {
            $points[$point->person_id][] = $point;
        }

        return $points;
    }

    /**
     * The address messages go to.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function getEmail(Person $person): ?ContactPoint
    {
        return $this->getEmailsByPerson([$person])[$person->id] ?? null;
    }

    /**
     * The address the person set for their messages, confirmed or not.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function getMessageEmail(Person $person): ?ContactPoint
    {
        return $this->messagePoint($person, ContactPointType::Email);
    }

    /**
     * The address messages go to of each of some people: the point marked for messages, where it is
     * confirmed, is the sign-in address, or the person has no sign-in address; else the sign-in address.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, ContactPoint> By the people's row keys.
     */
    #[\Override]
    public function getEmailsByPerson(array $people): array
    {
        if ($people === []) {
            return [];
        }
        $messages = [];
        $signIns = [];
        $query = ContactPoint::query()->whereIn('person_id', array_map(static fn (Person $person): int => $person->id, $people))
            ->where('type', ContactPointType::Email->value)
            ->where(static fn (Builder $marked): Builder => $marked->where('for_messages', true)->orWhere('for_sign_in', true))
            ->orderBy('id');
        foreach ($query->get() as $point) {
            if ($point->for_messages) {
                $messages[$point->person_id] ??= $point;
            }
            if ($point->for_sign_in) {
                $signIns[$point->person_id] ??= $point;
            }
        }
        $points = [];
        foreach ($people as $person) {
            $message = $messages[$person->id] ?? null;
            $signIn = $signIns[$person->id] ?? null;
            $point = $signIn === null || $message?->confirmed_at !== null ? $message : $signIn;
            if ($point !== null) {
                $points[$person->id] = $point;
            }
        }

        return $points;
    }

    /**
     * The phone number.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function getPhone(Person $person): ?ContactPoint
    {
        return $this->messagePoint($person, ContactPointType::Phone);
    }

    /**
     * The address each of some people set for their messages, confirmed or not.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, ContactPoint> By the people's row keys.
     */
    #[\Override]
    public function getMessageEmailsByPerson(array $people): array
    {
        return $this->messagePointsOf($people, ContactPointType::Email);
    }

    /**
     * The phone number of each of some people.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, ContactPoint> By the people's row keys.
     */
    #[\Override]
    public function getPhonesByPerson(array $people): array
    {
        return $this->messagePointsOf($people, ContactPointType::Phone);
    }

    /**
     * Write one corrected column, announcing the change when there is one.
     *
     * @param  Person  $person  The person.
     * @param  string  $column  `date_of_birth`.
     * @param  string  $field  The API's name of that column, which the hook names as changed.
     * @param  ?string  $value  Its new value.
     */
    private function correct(Person $person, string $column, string $field, ?string $value): Person
    {
        return $this->connections->connection()->transaction(function () use ($person, $column, $field, $value): Person {
            $this->standing->hold($person);
            $person->refresh();
            $person->setAttribute($column, $value);
            if ($person->isDirty()) {
                $person->save();
                $this->hooks->updated($person, [$field]);
            }

            return $person;
        });
    }

    /**
     * Whether a legal name sent would change a locked one: it differs from the one stored, its spaces at
     * the ends removed, and an ID check has accepted the stored one.
     *
     * @param  Person  $person  The person, as stored and held.
     * @param  ?string  $legalName  The legal name sent; null for none.
     */
    private function changesLockedName(Person $person, ?string $legalName): bool
    {
        return $legalName !== null && trim($legalName) !== $person->legal_name && $this->locks->isLocked($person);
    }

    /**
     * Put the names sent on the person's columns: the one place that writes either of the two names
     * (MEM-13). Each is stored with the spaces at its ends removed. A legal name written while the display
     * name was the same, or on a new person, writes the display name with it, unless a display name is sent
     * too, so the display name is a copy until the person changes it. A legal name that changes writes why
     * with it, the reason given or none, so each change's audit entry holds its own; until the column that
     * keeps it is there, no reason is written.
     *
     * @param  Person  $person  The person, as stored.
     * @param  ?string  $legalName  The new legal name; null leaves it.
     * @param  ?string  $displayName  The new display name; null leaves it, or lets it follow the legal name.
     * @param  ?string  $reason  Why the legal name changes; null for none.
     * @return list<string> The API's names of the fields that change.
     */
    private function fillNames(Person $person, ?string $legalName, ?string $displayName, ?string $reason): array
    {
        $legalName = $legalName === null ? null : trim($legalName);
        $displayName = $displayName === null ? null : trim($displayName);
        if ($legalName !== null && $displayName === null && $person->display_name === $person->legal_name) {
            $displayName = $legalName;
        }
        if ($legalName !== null) {
            $changes = $person->legal_name !== $legalName;
            $person->legal_name = $legalName;
            if ($changes && $this->reasonColumn->isThere()) {
                $person->legal_name_change_reason = $reason === null ? null : trim($reason);
            }
        }
        if ($displayName !== null) {
            $person->display_name = $displayName;
        }

        return array_values(array_filter(['legal_name' => 'legalName', 'display_name' => 'displayName'], static fn (string $column): bool => $person->isDirty($column), ARRAY_FILTER_USE_KEY));
    }

    /**
     * The person's point of a type that messages go to.
     *
     * @param  Person  $person  The person.
     * @param  ContactPointType  $type  Its type.
     */
    private function messagePoint(Person $person, ContactPointType $type): ?ContactPoint
    {
        return $this->messagePointsOf([$person], $type)[$person->id] ?? null;
    }

    /**
     * Each of some people's point of a type that messages go to, in one read.
     *
     * @param  list<Person>  $people  The people.
     * @param  ContactPointType  $type  Its type.
     * @return array<int, ContactPoint> By the people's row keys; a person with none is not there.
     */
    private function messagePointsOf(array $people, ContactPointType $type): array
    {
        if ($people === []) {
            return [];
        }
        $points = [];
        $query = ContactPoint::query()->whereIn('person_id', array_map(static fn (Person $person): int => $person->id, $people))
            ->where('type', $type->value)->where('for_messages', true)->orderBy('id');
        foreach ($query->get() as $point) {
            $points[$point->person_id] ??= $point;
        }

        return $points;
    }

    /**
     * Make an address the one messages go to by email, or remove it (MEM-21). For a person who signs in,
     * none, or their sign-in address in any case of letters, puts their messages on the sign-in address
     * and removes a separate one; the sign-in address itself is never rewritten here.
     *
     * @param  Person  $person  The person, saved and held.
     * @param  ?string  $value  The address; null for none.
     * @param  bool  $confirmed  Whether a new address counts as confirmed, as one an import brought does.
     * @return bool Whether the address messages are set to go to changed.
     */
    private function setMessageEmail(Person $person, ?string $value, bool $confirmed): bool
    {
        $signIn = ContactPoint::query()->where('person_id', $person->id)->where('for_sign_in', true)->first();
        if ($signIn === null || ($value !== null && mb_strtolower($value) !== mb_strtolower($signIn->value))) {
            return $this->setMessagePoint($person, ContactPointType::Email, $value, $confirmed);
        }
        if ($confirmed && $signIn->confirmed_at === null) {
            // The import vouches for the address it gives, which then counts as confirmed (R120).
            $signIn->confirmed_at = CarbonImmutable::instance($this->clock->now())->utc();
        }
        $current = $this->messagePoint($person, ContactPointType::Email);
        if ($current?->id === $signIn->id) {
            if ($signIn->isDirty()) {
                $signIn->save();
            }

            return false;
        }
        if ($current !== null) {
            $this->retire($person, $current);
        }
        $signIn->for_messages = true;
        $signIn->save();

        return true;
    }

    /**
     * Make an address the one messages of its type go to, or remove it.
     *
     * @param  Person  $person  The person, saved.
     * @param  ContactPointType  $type  Email or phone.
     * @param  ?string  $value  The address; null for none.
     * @param  bool  $confirmed  Whether the address counts as confirmed, as one an import brought does: a new
     *                           one, or the one stored already, which is then marked confirmed with
     *                           nothing announced (R120).
     * @return bool Whether the address changed.
     */
    private function setMessagePoint(Person $person, ContactPointType $type, ?string $value, bool $confirmed = false): bool
    {
        $confirmedAt = $confirmed ? CarbonImmutable::instance($this->clock->now())->utc() : null;
        $current = $this->messagePoint($person, $type);
        if ($value === null) {
            if ($current === null) {
                return false;
            }
            $this->retire($person, $current);

            return true;
        }
        if ($current !== null && $current->value === $value) {
            if ($confirmedAt !== null && $current->confirmed_at === null) {
                $current->confirmed_at = $confirmedAt;
                $current->save();
            }

            return false;
        }
        $same = ContactPoint::query()->where('person_id', $person->id)->where('type', $type->value)
            ->whereRaw('lower(value) = lower(?)', [$value])->orderBy('id')->first();
        if ($same !== null && $current !== null && $same->id === $current->id) {
            $current->value = $value;
            $current->save();

            return true;
        }
        if ($same !== null) {
            if ($current !== null) {
                $this->retire($person, $current);
            }
            $same->for_messages = true;
            $same->save();

            return true;
        }
        if ($current !== null && ! $current->for_sign_in) {
            $current->fill(['value' => $value, 'confirmed_at' => $confirmedAt, 'suppression_reason' => null]);
            $current->save();

            return true;
        }
        if ($current !== null) {
            $this->retire($person, $current);
        }
        (new ContactPoint([
            'person_id' => $person->id,
            'type' => $type,
            'value' => $value,
            'for_messages' => true,
            'for_sign_in' => false,
            'confirmed_at' => $confirmedAt,
            'suppression_reason' => null,
        ]))->save();

        return true;
    }

    /**
     * Stop sending messages to a point: a sign-in address stays, as one no longer for messages; any
     * other point is removed, and the person is marked changed with it, since a removed point names its
     * person no longer and what follows a change (the search copy among it) must still hear of the person.
     *
     * @param  Person  $person  Whose point it is.
     * @param  ContactPoint  $point  The point messages go to now.
     */
    private function retire(Person $person, ContactPoint $point): void
    {
        if ($point->for_sign_in) {
            $point->for_messages = false;
            $point->save();

            return;
        }
        $point->delete();
        $person->touch();
    }

    /**
     * Put a postal address, or none, on the person's columns.
     *
     * @param  Person  $person  The person.
     * @param  ?PostalAddress  $address  The address; null for none.
     */
    private function fillPostalAddress(Person $person, ?PostalAddress $address): void
    {
        $person->fill([
            'postal_line_1' => $address?->lines[0] ?? null,
            'postal_line_2' => $address?->lines[1] ?? null,
            'postal_line_3' => $address?->lines[2] ?? null,
            'postal_city' => $address?->city,
            'postal_region' => $address?->region,
            'postal_code' => $address?->postalCode,
            'postal_country' => $address?->country,
        ]);
    }

    /**
     * Put an emergency contact, or none, on the person's columns.
     *
     * @param  Person  $person  The person.
     * @param  ?EmergencyContact  $contact  The contact; null for none.
     */
    private function fillEmergencyContact(Person $person, ?EmergencyContact $contact): void
    {
        $person->fill([
            'emergency_contact_name' => $contact?->name,
            'emergency_contact_phone' => $contact?->phone,
            'emergency_contact_relationship' => $contact?->relationship,
        ]);
    }
}
