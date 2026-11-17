<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\MessageTransportAbility;
use App\Enums\Integrations\PlaceMemberChange;
use App\Enums\Integrations\PlaceNotCreated;
use App\Support\Refusal;

/**
 * The calls of {@see MessageTransportAbility::KeepsPlaceMembers} (docs/design.md SLK-1, SLK-4, D288): a
 * message transport that keeps the members of its shared places lists the places it can keep, creates
 * one, joins one, reads a place's members a page at a time, adds accounts to a place and removes one.
 *
 * A place is named by its id at the outside system, as a message to a shared place names it, and an
 * account by its address there, as a message to a person names it. The transport decides nothing about
 * who belongs in a place (P14): the core works that out and asks for each change. A change answers done,
 * not allowed there, or a refusal with code `unavailable` when the outside system cannot be asked now,
 * so the core changes nothing and asks again on its next run (SLK-11).
 */
interface PlaceMemberKeeper
{
    /**
     * Read one page of the places it can keep, in the outside system's own order. A place whose members
     * the outside system never lets anyone remove, one that is archived and one shared with another
     * organization are not listed. A page can hold fewer places than the one before, or none, and still
     * have a next one.
     *
     * @param  ?string  $cursor  The `nextCursor` of the page before; null for the first page.
     * @return MessagePlacePage|Refusal A refusal with code `malformed` for a cursor it did not give;
     *                                  `unavailable` when it cannot be asked now.
     */
    public function listPlaces(?string $cursor): MessagePlacePage|Refusal;

    /**
     * Create a place, of which the transport's own account is then a member.
     *
     * @param  string  $name  Its name, as a person typed it.
     * @param  bool  $private  Whether only its members see it.
     * @return MessagePlace|PlaceNotCreated|Refusal The place made; {@see PlaceNotCreated::NameTaken} when a
     *                                              place has the name; {@see PlaceNotCreated::NotAllowed}
     *                                              when the outside system does not take the name or does
     *                                              not let the transport create a place; a refusal with
     *                                              code `unavailable` when it cannot be asked now.
     */
    public function createPlace(string $name, bool $private): MessagePlace|PlaceNotCreated|Refusal;

    /**
     * Make the transport's own account a member of a place, which it must be to add accounts there. It
     * is done when the account already is one.
     *
     * @param  string  $place  The place's id.
     * @return PlaceMemberChange|Refusal {@see PlaceMemberChange::NotAllowed} for a place it cannot join,
     *                                   which a member of the place must add it to by hand; a refusal with
     *                                   code `unavailable` when it cannot be asked now.
     */
    public function joinPlace(string $place): PlaceMemberChange|Refusal;

    /**
     * Read one page of the accounts that are members of a place, the transport's own among them.
     *
     * @param  string  $place  The place's id.
     * @param  ?string  $cursor  The `nextCursor` of the page before; null for the first page.
     * @return PlaceMemberPage|Refusal A refusal with code `noWorkingChannel` for a place it cannot read;
     *                                 `malformed` for a cursor it did not give; `unavailable` when it
     *                                 cannot be asked now.
     */
    public function listPlaceMembers(string $place, ?string $cursor): PlaceMemberPage|Refusal;

    /**
     * Add accounts to a place, at most {@see PlaceAdditions::MOST} in one call. An account that is
     * already a member is added.
     *
     * @param  string  $place  The place's id.
     * @param  list<string>  $accounts  The accounts' addresses, each once.
     * @return PlaceAdditions|Refusal Which were added and which the outside system does not allow there;
     *                                a refusal with code `unavailable` when it cannot be asked now, and
     *                                the core asks again on its next run, when an account added before
     *                                the refusal is found a member.
     *
     * @throws \InvalidArgumentException When no account is given, more than the most, or one twice.
     */
    public function addPlaceMembers(string $place, array $accounts): PlaceAdditions|Refusal;

    /**
     * Remove one account from a place. It is done when the account is not a member.
     *
     * @param  string  $place  The place's id.
     * @param  string  $account  The account's address.
     * @return PlaceMemberChange|Refusal {@see PlaceMemberChange::NotAllowed} when the outside system does
     *                                   not let the transport remove it there; a refusal with code
     *                                   `unavailable` when it cannot be asked now.
     */
    public function removePlaceMember(string $place, string $account): PlaceMemberChange|Refusal;
}
