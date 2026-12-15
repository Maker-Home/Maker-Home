<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Http\Resources\Reference;
use App\Http\Resources\SessionRequests\SessionSummary;
use App\Support\Contract\References;

/**
 * How a certification is refreshed, as a holding names it (docs/design.md CERT-7, CERT-8, CERT-10): its
 * refresher program and the program's next session that is published, not canceled, not private and not
 * started, worked out when asked.
 */
final readonly class CertificationRefresher
{
    /**
     * @param  Reference  $program  The refresher program.
     * @param  ?SessionSummary  $nextSession  Its next session, the one that starts first; null where none is scheduled.
     */
    public function __construct(
        #[References('program')] public Reference $program,
        public ?SessionSummary $nextSession,
    ) {}
}
