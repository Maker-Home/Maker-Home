<?php

declare(strict_types=1);

namespace App\Services\IdentityChecks;

use App\Contracts\People\PersonRepository;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Models\IdentityChecks\IdentityCheck;
use App\Models\People\Person;
use App\Services\People\LegalNameLocks;
use App\Services\People\UnmergedPeople;
use App\Support\ActedBy;
use App\Support\Audit\RecordGone;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * An ID check that accepts the legal name (docs/design.md MEM-13, MEM-18): whoever checks a person's
 * government ID reads the legal name on record and, where the ID shows another, sends it with the check.
 * The name is written first, through the one write path, so the display name follows it, with no reason,
 * and the check after it, in one transaction. The person's row is held first, sent a name or not, so a
 * change of the name made meanwhile either lands before the check or reads the lock. Saving the check
 * locks the name. A name other than one an
 * earlier check accepted is refused, and nothing is recorded; the name that is on record already is
 * taken and writes nothing. Whether the check may carry a name at all (only with a government ID), and
 * who may record it, the operation asks before.
 */
final readonly class LegalNameAcceptance
{
    /**
     * @param  ConnectionResolverInterface  $connections  The one transaction of the name and the check. Its default connection is asked at each call.
     * @param  PersonRepository  $people  Writes the legal name.
     * @param  IdentityChecks  $checks  Records the check.
     * @param  UnmergedPeople  $standing  Holds the person's row first.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private PersonRepository $people,
        private IdentityChecks $checks,
        private UnmergedPeople $standing,
    ) {}

    /**
     * Record the check, with the legal name as the ID shows it where one is sent. The caller has its actor
     * set.
     *
     * @param  Person  $person  Whose document it was.
     * @param  IdentityDocumentType  $type  The type of document.
     * @param  ActedBy  $checkedBy  Who looked at it: an admin, or the integration key that records it for one.
     * @param  ?string  $legalName  The legal name as the ID shows it; null to leave the one on record.
     * @return IdentityCheck|Refusal A refusal with code `legalNameLocked` for a name other than the one an
     *                               earlier check accepted.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function record(Person $person, IdentityDocumentType $type, ActedBy $checkedBy, ?string $legalName): IdentityCheck|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($person, $type, $checkedBy, $legalName): IdentityCheck|Refusal {
            $this->standing->hold($person);
            if ($legalName !== null && $this->people->setLegalName($person, $legalName) instanceof Refusal) {
                return LegalNameLocks::checkRefused();
            }

            return $this->checks->record($person, $type, $checkedBy);
        });
    }
}
