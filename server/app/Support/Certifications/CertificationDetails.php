<?php

declare(strict_types=1);

namespace App\Support\Certifications;

use App\Enums\Certifications\RenewalMethod;
use App\Models\Areas\Area;
use App\Models\Programs\Program;
use App\Support\Requirements\RequirementToSet;

/**
 * Everything an admin gives a certification when they define it (docs/design.md CERT-1, CERT-6, CERT-7, CERT-15),
 * as typed values, the area, the programs and the agreements it requires found already.
 */
final readonly class CertificationDetails
{
    /**
     * @param  string  $name  Its name, 1 to 100 characters.
     * @param  string  $description  Plain text, up to 2000 characters; empty for none.
     * @param  ?Area  $area  The area it belongs to, not retired and locked; null for none.
     * @param  ?int  $validityDays  How many days a period lasts; null where it never expires.
     * @param  int  $renewalOpensDays  How many days before a period ends renewal opens.
     * @param  int  $renewableDaysAfterExpiry  How many days after a period ends it can still be renewed.
     * @param  list<RenewalMethod>  $renewalMethods  The ways it may be renewed.
     * @param  ?Program  $program  The program whose completion grants it; null for none.
     * @param  ?Program  $refresherProgram  The program that refreshes it; null for none.
     * @param  bool  $removesFromProgramChannel  Whether a person whose holding expires or is revoked leaves the channel of the program that grants it.
     * @param  list<RequirementToSet>  $requirements  What a person must have before it is granted to them, in order, each checked; none for none.
     */
    public function __construct(
        public string $name,
        public string $description,
        public ?Area $area,
        public ?int $validityDays,
        public int $renewalOpensDays,
        public int $renewableDaysAfterExpiry,
        public array $renewalMethods,
        public ?Program $program,
        public ?Program $refresherProgram,
        public bool $removesFromProgramChannel = false,
        public array $requirements = [],
    ) {}
}
