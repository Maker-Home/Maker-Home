<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Services\IdentityChecks\IdentityChecks;
use App\Support\Refusal;

/**
 * Whether a person's legal name is locked (docs/design.md MEM-13, MEM-18): derived each time and never
 * stored. It is locked while a check that counts is on record, exactly the answer
 * {@see IdentityChecks::latestOf()} gives: a check of a government ID made by somebody else. A check of a
 * proof of address alone never locks it, and a merge that moves a check moves the lock with it. Once
 * locked, only an admin who may correct names changes it, with a reason.
 */
final readonly class LegalNameLocks
{
    /**
     * @param  IdentityChecks  $checks  The checks on record.
     */
    public function __construct(private IdentityChecks $checks) {}

    /**
     * Whether one person's legal name is locked.
     *
     * @param  Person  $person  The person.
     */
    public function isLocked(Person $person): bool
    {
        return isset($this->lockedOf([$person->id])[$person->id]);
    }

    /**
     * Whose legal names are locked, of some people, in one read.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, true> By person's row key; a person whose name is not locked is left out.
     */
    public function lockedOf(array $personKeys): array
    {
        return array_map(static fn (mixed $checkedAt): bool => true, $this->checks->latestOf($personKeys));
    }

    /**
     * The refusal of a change of a locked legal name by anyone but an admin who gives a reason.
     */
    public static function changeRefused(): Refusal
    {
        return new Refusal(RefusalCode::LegalNameLocked, 'You can\'t change this legal name after the ID check. An admin can change it.', 'An ID check accepted the legal name, so only setPersonLegalName changes it, with a reason (MEM-13).');
    }

    /**
     * The refusal of an ID check that sends a legal name other than the one an earlier check accepted.
     */
    public static function checkRefused(): Refusal
    {
        return new Refusal(RefusalCode::LegalNameLocked, 'You can\'t change a legal name that an earlier ID check accepted. An admin can change it.', 'An earlier ID check accepted the legal name, so only setPersonLegalName changes it, with a reason (MEM-13).');
    }
}
