<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Enums\People\SignInAddressResult;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Models\People\SignInAddressCheck;
use App\Support\ActedBy;
use App\Support\Audit\RecordGone;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * The sign-in address rule (docs/design.md D124, MEM-20, MEM-21): a person signs in with at most one
 * email address, and no two people sign in with the same one, ignoring case.
 *
 * A change is made here only once it is confirmed from the new address; asking for that confirmation,
 * and the reauthentication, belong to the sign-in part. A change for another person first records that a
 * photo ID was seen, of what type and by whom, and that check allows one change. Every change is
 * written as a {@see SignInAddressChange}, holding the address replaced where no later edit reaches it,
 * and announces `signInAddress.changed` naming the new point and that record, so the notice reaches the
 * old address, the undo can restore it, and the person's other sign-in sessions end (MSG-2, SEC-21). A
 * person who signs in has one email address: where their messages go to it, a change moves them to the
 * new address in the same transaction, and an undo always ends with them on the restored address, any
 * separate address removed (MEM-21). A
 * person merged into another is not found here: a write about them throws {@see RecordGone}, which the
 * operation answers as not found. An address already used by another person is answered
 * {@see SignInAddressResult::Taken}, which the operation answers exactly as a change, so nobody learns
 * who else is on file (SEC-16).
 */
interface SignInAddressRepository
{
    /**
     * The name of the lock an address is held under while it is given, before the address in lower case:
     * a part that decides whom an address goes to takes it first, so no change of it comes between.
     */
    public const string LOCK_PREFIX = 'people.signInAddress:';

    /**
     * The person's sign-in address, or null when they have no sign-in.
     *
     * @param  Person  $person  The person.
     */
    public function findForPerson(Person $person): ?ContactPoint;

    /**
     * The sign-in address of each of some people, in one read.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, ContactPoint> By the people's row keys; a person with no sign-in is not there.
     */
    public function getByPerson(array $people): array;

    /**
     * Whether another person than the one given signs in with an address, ignoring case.
     *
     * @param  string  $address  The address.
     * @param  ?Person  $except  The person asking for it, who may hold it already.
     */
    public function isSignInAddressTaken(string $address, ?Person $except = null): bool;

    /**
     * The person who signs in with an address, ignoring case, other than the one given; null where nobody
     * does. A sign-in address is one person's alone, so there is at most one.
     *
     * @param  string  $address  The address.
     * @param  ?Person  $except  A person not to answer.
     */
    public function findHolder(string $address, ?Person $except = null): ?Person;

    /**
     * Make an address the person's own sign-in address, as they asked, signed in and with a
     * reauthentication, once it is confirmed from that address (MEM-21).
     *
     * @param  Person  $person  The person, who stands.
     * @param  string  $address  The new address, confirmed.
     * @param  ?PublicId  $signInSessionId  The sign-in session the person made the change in, which the
     *                                      change records, so that one session is kept when every other
     *                                      of theirs is ended (SEC-21, R89); null where none made it, such
     *                                      as a fixture.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function changeOwnAddress(Person $person, string $address, ?PublicId $signInSessionId = null): SignInAddressResult;

    /**
     * Give a person who has no sign-in yet their first sign-in address, not yet confirmed, inside the
     * caller's transaction: what joining online gives the new person it makes, whose set-up link goes to
     * that address (MEM-4). It is recorded and announced as any change of the address is. An address
     * another person signs in with is answered {@see SignInAddressResult::Taken}: it is kept as an ordinary
     * email point of the person, the one messages go to where they have none, with the same reads and writes
     * of like weight, so the time it takes tells nothing (SEC-16).
     *
     * @param  Person  $person  The person, who stands and has no sign-in address.
     * @param  string  $address  The address they typed.
     *
     * @throws RecordGone When the person was merged into another.
     * @throws \LogicException When the person has a sign-in address already.
     */
    public function setFirstAddress(Person $person, string $address): SignInAddressResult;

    /**
     * Give or replace the sign-in address of a person whose address nobody has confirmed, inside the caller's
     * transaction: what the payer of a plan does for a child they added, who has not set up their sign-in
     * (MEM-2, D271). It is recorded and announced as any change of the address is, and counts as unconfirmed
     * until the link sent to it is pressed. An address another person signs in with is answered
     * {@see SignInAddressResult::Taken}, and kept as {@see setFirstAddress()} keeps one; their sign-in address is
     * left as it was.
     *
     * @param  Person  $person  The person, who stands and has no confirmed sign-in address.
     * @param  string  $address  The address the payer typed.
     *
     * @throws RecordGone When the person was merged into another.
     * @throws \LogicException When the person's sign-in address is confirmed.
     */
    public function setUnconfirmedAddress(Person $person, string $address): SignInAddressResult;

    /**
     * Mark a person's sign-in address confirmed, inside the caller's transaction, where it is still the
     * address given, ignoring case: what pressing a set-up link sent to it proves (MEM-4). Nothing is
     * announced, as nothing about the address changed.
     *
     * @param  Person  $person  The person, who stands.
     * @param  string  $address  The address the link was sent to.
     * @return bool Whether the sign-in address is the one given, and so is confirmed now.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function confirm(Person $person, string $address): bool;

    /**
     * Undo a person's own change of their sign-in address from the old address (MEM-21, R95): the
     * address it replaced is put back, as a change of its own recorded as the undo of that one, made in
     * no session, so every other session of theirs ends.
     *
     * @param  Person  $person  The person, who stands.
     * @param  SignInAddressChange  $change  The change to undo.
     * @return SignInAddressResult|Refusal {@see SignInAddressResult::Taken} when the old address is
     *                                     somebody else's sign-in address now, and nothing changes; a
     *                                     refusal with code `unknownReference` when the change is not the
     *                                     person's own latest change of their sign-in address, replaced
     *                                     none, or is itself an undo.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function undoOwnChange(Person $person, SignInAddressChange $change): SignInAddressResult|Refusal;

    /**
     * Whether an admin may change a person's sign-in address for them now (MEM-21): the one answer,
     * asked when the change is asked and again when it is confirmed.
     *
     * @param  Person  $person  The person.
     * @param  bool  $bySystemAdmin  Whether the admin holds the global admin permission.
     * @return ?Refusal A refusal with code `roleHolder` when the person holds a role and the admin
     *                  does not hold the global admin permission; null when they may.
     */
    public function checkChangeForAnother(Person $person, bool $bySystemAdmin): ?Refusal;

    /**
     * Record that an admin checked a photo ID against the person in front of them (MEM-21, D119), for
     * a change to one address.
     *
     * @param  Person  $person  The person whose ID was seen.
     * @param  string  $idTypeSeen  What type of document it was.
     * @param  ActedBy  $seenBy  The admin, or the integration key that records the check for one.
     * @param  string  $newAddress  The address the admin asks for, the only one the check allows.
     * @param  bool  $bySystemAdmin  Whether the admin holds the global admin permission, which
     *                               decides at confirmation whether a role holder may be changed.
     * @return SignInAddressCheck|Refusal The check; a refusal with code `ownRecord` when the admin who saw
     *                                    the ID is the person, or a key's maker is, who changes their own address on the
     *                                    sign-in pages' security page instead, and nothing is kept.
     *
     * @throws RecordGone When either was merged into another person.
     */
    public function recordIdCheck(Person $person, string $idTypeSeen, ActedBy $seenBy, string $newAddress, bool $bySystemAdmin): SignInAddressCheck|Refusal;

    /**
     * Make an address a person's sign-in address for them, once it is confirmed from that address: how
     * a person whose address is dead or shared, or who has none, is given one (MEM-21).
     *
     * @param  Person  $person  The person, who stands.
     * @param  string  $address  The new address, confirmed.
     * @param  SignInAddressCheck  $check  The ID check made for this person, for this address, not used.
     * @return SignInAddressResult|Refusal Every outcome uses the check. A refusal changes nothing: code
     *                                     `unknownReference` when the check was used, is older than the
     *                                     setting `idCheckSeconds`, or was made for another address, so
     *                                     the ID is seen again; `roleHolder` when the person holds a
     *                                     role now and the check was not a system admin's.
     *
     * @throws \LogicException When the check is of another person.
     * @throws RecordGone When the person was merged into another.
     */
    public function changeAddressForAnother(Person $person, string $address, SignInAddressCheck $check): SignInAddressResult|Refusal;

    /**
     * Take the sign-in mark off the point a merge does not keep, and record it as a change of the kept
     * person's sign-in address from that point's address to the one kept (MEM-14). Called only by the
     * merge, inside its transaction, after it has locked both people.
     *
     * @param  ContactPoint  $released  The point that stops being a sign-in address.
     * @param  ContactPoint  $chosen  The sign-in address the merge keeps.
     * @param  Person  $kept  The person kept.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function releaseAddressForMerge(ContactPoint $released, ContactPoint $chosen, Person $kept): SignInAddressChange;

    /**
     * A change of a sign-in address by its public id, as a hook names it, for the notice to the old
     * address and its undo; null when there is none.
     *
     * @param  string  $publicId  The id as the hook gave it.
     */
    public function findChange(string $publicId): ?SignInAddressChange;

    /**
     * The person's latest change of their sign-in address that ends their other browsers' sessions: any
     * but one a merge records and the first, which replaces no address. A browser's session made before it, other than the one it was made
     * in, is not live (SEC-21), whether or not the listener that records the end has run.
     *
     * @param  Person  $person  The person.
     */
    public function findLatestChangeEndingSessions(Person $person): ?SignInAddressChange;

    /**
     * The person's latest change of their sign-in address of any type, the first and an undo among them;
     * null when there is none. Its two addresses stay known to be the person's, so the notice of it and
     * the undo's link reach the old address whatever else is on the record (MEM-21).
     *
     * @param  Person  $person  The person.
     */
    public function findLatestChange(Person $person): ?SignInAddressChange;

    /**
     * Whether a change of the person's sign-in address made now would send their messages to the new
     * address too (MEM-21): where their messages go to their sign-in address and the import source is
     * not in charge of their details (MIG-25), or where they have no address for messages at all. A
     * separate address for messages is left where it is, and so is the address of a person with no
     * sign-in address yet, whose first one moves nothing.
     *
     * @param  Person  $person  The person.
     */
    public function isMessageEmailFollowing(Person $person): bool;
}
