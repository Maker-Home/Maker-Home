<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\GrantMethod;
use App\Http\Requests\Certifications\GrantCertificationRequest;
use App\Http\Resources\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Services\Certifications\CertificationAnswers;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationReferences;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Grant a person a certification by hand (docs/design.md CERT-4, CERT-7, SEC-59): after a one-to-one
 * check, with a note. An admin presses Grant on a person's page or on a certification's. It gives a first
 * grant, which starts a holding whose period starts today; a renewal of a holding due for renewal or
 * expired, whose period starts the day after the old one ends, where the certification is renewed by a
 * new grant; or a grant after a lapse, whose period starts today. It is refused for a holder still current
 * before renewal opens, for a certification not granted by hand, and for a person who does not meet every
 * requirement of its joined list (CERT-15), unless it is sent past them by a caller who grants it through a
 * role, or a key through its own permissions, when the grant records what was unmet. An area's steward
 * grants the certifications managed from their area alone, and an instructor for their own classes those
 * their course grants or refreshes: any other is refused exactly as one that does not exist is refused them. It asks a recent
 * reauthentication. A repeat with the same idempotency key is answered with the first answer and grants
 * nothing.
 */
final readonly class GrantCertification
{
    /**
     * @param  CertificationHoldings  $holdings  The holdings.
     * @param  CertificationReferences  $references  The certification the body names.
     * @param  CertificationAnswers  $answers  The answer.
     * @param  ActedByCaller  $actors  Who grants it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the grant keeps the key yet.
     */
    public function __construct(
        private CertificationHoldings $holdings,
        private CertificationReferences $references,
        private CertificationAnswers $answers,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Grant it.
     *
     * @param  GrantCertificationRequest  $request  The certification and the note.
     * @param  Person  $personId  The person the path named.
     * @return CertificationHolding|Refusal The holding as it now stands, or a refusal with code
     *                                      `unknownReference` for a certification not found,
     *                                      `permissionNotHeld` for a grant past the requirements by a caller
     *                                      who may not send it,
     *                                      `notGrantedByHand`, `requirementsNotMet`, `certificationHeld` or
     *                                      `renewalMethodNotAllowed`; for a certification that carries
     *                                      permissions, `ownRecord` for a grant to the caller or a key's
     *                                      maker and `permissionNotHeld` for a caller who does not hold them
     *                                      by a role (PRM-7); `unavailable` for a key while the update that
     *                                      keeps it has not run.
     */
    public function __invoke(GrantCertificationRequest $request, Person $personId): CertificationHolding|Refusal
    {
        $caller = Caller::of($request);
        $certification = $this->references->certification($caller, Permission::CertificationsCertificationHoldingCreate, $request->certificationId(), 'certificationId');
        if ($certification instanceof Refusal) {
            return $certification;
        }
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'grant certifications', ['certification_grants.granted_by_integration_key_id', 'certification_holdings.revoked_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $holding = $this->holdings->grant($personId, $certification, GrantMethod::Hand, $by, $request->note(), overrideUnmetRequirements: $request->overrideUnmetRequirements());

        return $holding instanceof Refusal ? $holding : $this->answers->holding($holding, $caller);
    }
}
