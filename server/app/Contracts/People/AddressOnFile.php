<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Person;

/**
 * The one answer to whether an email address is on file (docs/design.md D224, MEM-4, MIG-4, SEC-16): the
 * record that signs in with it, or else each record the move brought from the old system that signs in
 * with no address yet and holds it confirmed, since that record is still the person's. An address typed
 * elsewhere that nobody proved is on file for nobody.
 *
 * Joining asks it before a visitor joins as someone new, the press that confirms a registration's
 * address asks it for the record the registrations move to, and registering without signing in asks it
 * of the address typed, for a block from registering (EVT-4, EVT-21). No other code decides it. What it
 * answers is never told to a caller who could not already show the address is theirs, but where joining
 * accepts that (D224), and but for the one fact a blocked address is refused by, in words that give no
 * reason and name nobody (EVT-4).
 */
interface AddressOnFile
{
    /**
     * The records an address is on file for, ignoring case: the one that signs in with it, or else each
     * record the move brought that signs in with no address and holds it confirmed, oldest first; none where it is on file
     * for nobody.
     *
     * @param  string  $email  The address typed.
     * @param  ?Person  $except  A person left out, as the buyer whose own record a purchase made.
     * @return list<Person>
     */
    public function listByEmail(string $email, ?Person $except = null): array;
}
