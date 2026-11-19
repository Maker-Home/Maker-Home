<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Catalogue\Permission;
use App\Support\Contract\ShownWith;

/**
 * What the person of one registration on the roster of an event holds of the certifications required to
 * enter (docs/design.md MEM-5, MEM-22, CERT-2), given only to a caller who may see everyone's holdings:
 * a caller whose holding of that permission is limited to an area or a course, and an instructor who has
 * only the class, is given none of it. It names no record, so its permission is asked for every record
 * and never of the event. Worked out from the holdings that count now, never stored, by the reader the
 * onboarding tool's list of people keeps to.
 */
final readonly class RegistrantCertifications
{
    /**
     * @param  bool  $holdsCertificationsToEnter  Whether the person holds every certification required to enter, each counting now as the access decision counts a holding. Where nothing is required to enter, everyone holds it.
     */
    public function __construct(
        #[ShownWith(Permission::CertificationsHoldingView)] public bool $holdsCertificationsToEnter,
    ) {}
}
