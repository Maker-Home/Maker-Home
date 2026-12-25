<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Support\Audit\RecordGone;
use App\Support\People\NewPerson;
use App\Support\People\UpdateDetailsRequest;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * People's records (MEM-1, MEM-13): making a person, finding one, and changing what is
 * kept about them. Every write is one transaction, joined to the caller's when one is open, and needs
 * somebody known to be acting (AUD-1); each announces `person.created` or `person.updated`. A change of
 * a person merged into another writes nothing and throws {@see RecordGone}, answered as not found.
 *
 * Whether a caller may make a change is the permission function's, asked before any of this. The date
 * of birth is corrected apart from the other details, by the operation that requires a role (MEM-1,
 * AGE-1, PRM-10), and the legal name is set so as well; the other details, the two names among them, are
 * kept up to date by the person, a guardian or an admin. Wherever the legal name is written, the display
 * name is written with it while the two were the same, and why it changed is written with it, the reason
 * given or none (MEM-13). Once an ID check has accepted the legal name it is locked, as derived from
 * the checks on record: it changes only where a reason is given, which only the operation that requires
 * a role takes.
 */
interface PersonRepository
{
    /**
     * Make a person with no sign-in (MEM-20): a sign-in address is given only through
     * {@see SignInAddressRepository}.
     *
     * @param  NewPerson  $details  What the record starts with.
     */
    public function create(NewPerson $details): Person;

    /**
     * A person who stands, by their public id: null for an id of the wrong shape, one never given, or a
     * person merged into another (MEM-14).
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Person;

    /**
     * The people who stand among some public ids, as {@see find()} answers each, read in one statement for them
     * all: an id of the wrong shape, one never given and a person merged into another are left out.
     *
     * @param  list<string>  $publicIds  The ids as they arrived.
     * @return array<string, Person> By public id.
     */
    public function findMany(array $publicIds): array;

    /**
     * The public ids of every record merged into the person with a public id, through any number of
     * merges (MEM-14): the merged records name the person kept and are never removed, so the kept
     * person's history is read under all of them. None for an id that names nobody.
     *
     * @param  string  $publicId  The kept person's id.
     * @return list<string>
     */
    public function getMergedIds(string $publicId): array;

    /**
     * For each of some people's public ids that names a record merged into another, the public id of the
     * person it now leads to (MEM-14). An id of a person who stands, or of nobody, is not in the answer.
     *
     * @param  list<string>  $publicIds  The ids, as an answer would name them.
     * @return array<string, string> Merged id to the kept person's id.
     */
    public function resolveMergedIds(array $publicIds): array;

    /**
     * Change the details sent and leave the rest (MEM-13). An email address sent is the one messages go
     * to, never the sign-in address, which is changed only through {@see SignInAddressRepository} (MEM-21): for a
     * person who signs in, a separate address for messages, and none, or their sign-in address itself in
     * any case of letters, sends their messages to the sign-in address again and removes the separate one.
     * No email address sent ever gives a point the sign-in mark, nor changes the sign-in address. A
     * change that changes nothing writes and announces nothing. A legal name other than the one stored is
     * refused whole while the name is locked. An age saved is refused whole while a date of birth is on
     * record, and while the column that keeps it is not there yet.
     *
     * @param  Person  $person  The person, who stands.
     * @param  UpdateDetailsRequest  $change  What to change.
     * @return Person|Refusal A refusal with code `legalNameLocked` for a change of a locked legal name;
     *                        `dateOfBirthOnRecord` naming `statedAge` for an age saved beside a date of
     *                        birth; `unavailable` for an age saved while its migration is pending.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function updateDetails(Person $person, UpdateDetailsRequest $change): Person|Refusal;

    /**
     * Set a person's legal name (MEM-13): by an ID check that accepts it, and by the import. The display
     * name follows it while the two were the same, and no reason is written with it. A name that changes
     * nothing writes nothing.
     *
     * @param  Person  $person  The person.
     * @param  string  $legalName  The legal name as one text.
     * @return Person|Refusal A refusal with code `legalNameLocked` for a change of a locked legal name.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function setLegalName(Person $person, string $legalName): Person|Refusal;

    /**
     * Correct a person's legal name: called only by the operation that requires a role (MEM-1, MEM-13).
     * The display name follows it while the two were the same, and the reason is written with it. Whether
     * the name is locked is read under the person's lock, and so are the refusals it brings. A name that
     * changes nothing writes nothing.
     *
     * @param  Person  $person  The person.
     * @param  string  $legalName  The legal name as one text.
     * @param  ?string  $reason  Why it changes; null for none, which a locked name refuses.
     * @param  ?PublicId  $by  The person answerable for the correction, whose own locked name is refused: the person correcting it, or the maker of the integration key that does; null for none.
     * @return Person|Refusal A refusal with code `ownRecord` for the corrector's own locked name, and
     *                        `invalidArgument` for a locked name without a reason, or a reason or a locked name
     *                        before the update that keeps the reason has run.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function correctLegalName(Person $person, string $legalName, ?string $reason, ?PublicId $by): Person|Refusal;

    /**
     * Mark the address a person's messages go to as confirmed, once its owner has shown they receive at
     * it: by pressing the link sent there (SEC-14, NTF-7).
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The address the link was sent to, ignoring case.
     * @return bool Whether it is the address their messages go to now, confirmed; false when the address
     *              was changed since, so nothing was confirmed.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function confirmEmail(Person $person, string $address): bool;

    /**
     * Mark the phone number a person's messages go to as confirmed, once its owner has shown they receive at
     * it: by typing back the code texted there (SEC-14, MSG-9). The import of consent to texts calls it
     * too, for a number it brought with a consent.
     *
     * @param  Person  $person  The person.
     * @param  string  $number  The number as it is on record, as written, which the code was sent to.
     * @return bool Whether it is the number their messages go to now, confirmed; false when the number was
     *              changed since, so nothing was confirmed.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function confirmPhone(Person $person, string $number): bool;

    /**
     * Correct or remove a person's date of birth: called only by the operation that requires a role,
     * because the age band follows from it and an age line is a limit nobody lifts for themselves
     * (AGE-1, PRM-10).
     *
     * @param  Person  $person  The person.
     * @param  ?\DateTimeImmutable  $dateOfBirth  The day of birth; null removes it.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function correctDateOfBirth(Person $person, ?\DateTimeImmutable $dateOfBirth): Person;

    /**
     * Write the date of birth a person gave themselves, where their record still holds none, inside the
     * caller's transaction: joining online asks it of a person on record who holds none (MEM-4, AGE-1).
     * A date already on record is left as it is, and only the operation that requires a role changes it.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $dateOfBirth  The day they gave.
     * @return bool Whether it was written.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function setDateOfBirth(Person $person, \DateTimeImmutable $dateOfBirth): bool;

    /**
     * Write the date of birth a person gives on their own record, once (PRM-10), through
     * {@see setDateOfBirth()}: under the person's lock, the same day already on record is answered with the
     * record as it stands and nothing written, another day is refused `ownRecord`, and otherwise the check is
     * asked of the record as held, and the day written where it answers no refusal. So two sends at once
     * write once.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $dateOfBirth  The day they give.
     * @param  \Closure(Person): ?Refusal  $check  The refusal the day is given under, asked of the held record; null for none.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function setOwnDateOfBirth(Person $person, \DateTimeImmutable $dateOfBirth, \Closure $check): Person|Refusal;

    /**
     * Every way to reach the person, the sign-in address among them, oldest first.
     *
     * @param  Person  $person  The person.
     * @return list<ContactPoint>
     */
    public function getContactPoints(Person $person): array;

    /**
     * Every way to reach each of some people, as {@see getContactPoints()} answers for one, in one read.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, list<ContactPoint>> By the people's row keys; a person with none is not there.
     */
    public function getContactPointsByPerson(array $people): array;

    /**
     * The address messages go to, or null when there is none (MEM-21, SEC-14). For a person who signs in
     * it is the address they set for messages once that is confirmed, and until then, or where they set
     * none, their sign-in address: an address they typed and nobody proved is sent its confirming link
     * and nothing else. For a person with no sign-in it is the address they set, confirmed or not.
     *
     * @param  Person  $person  The person.
     */
    public function getEmail(Person $person): ?ContactPoint;

    /**
     * The address the person set for their messages, confirmed or not, as their record shows it: their
     * sign-in address where their messages go there, a separate address they added, or null for none.
     * Where messages are sent is {@see getEmail()}'s answer.
     *
     * @param  Person  $person  The person.
     */
    public function getMessageEmail(Person $person): ?ContactPoint;

    /**
     * The address messages go to of each of some people, as {@see getEmail()} answers for one, in one read.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, ContactPoint> By the people's row keys; a person with none is not there.
     */
    public function getEmailsByPerson(array $people): array;

    /**
     * The person's phone number, or null when there is none.
     *
     * @param  Person  $person  The person.
     */
    public function getPhone(Person $person): ?ContactPoint;

    /**
     * The address each of some people set for their messages, as {@see getMessageEmail()} answers for one, in
     * one read.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, ContactPoint> By the people's row keys; a person with none is not there.
     */
    public function getMessageEmailsByPerson(array $people): array;

    /**
     * The phone number of each of some people, as {@see getPhone()} answers for one, in one read.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, ContactPoint> By the people's row keys; a person with none is not there.
     */
    public function getPhonesByPerson(array $people): array;
}
