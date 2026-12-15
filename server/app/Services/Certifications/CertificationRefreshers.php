<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Http\Resources\Certifications\CertificationRefresher;
use App\Http\Resources\Reference;
use App\Models\Certifications\Certification;
use App\Models\Programs\Program;
use App\Services\SessionRequests\NextSessions;

/**
 * The refresher of each certification, with the refresher program's next class (docs/design.md CERT-7,
 * CERT-8, CERT-10): what a holding answers and what the notices of expiry name. The next session is the one
 * a program's own answer gives ({@see NextSessions}), read once for all the refresher programs asked about.
 */
final readonly class CertificationRefreshers
{
    /**
     * @param  NextSessions  $next  Each refresher program's next class.
     */
    public function __construct(private NextSessions $next) {}

    /**
     * The refresher of each of some certifications.
     *
     * @param  list<Certification>  $certifications  The certifications, saved.
     * @return array<int, CertificationRefresher> By the certifications' row keys; one with no refresher program is left out.
     */
    public function of(array $certifications): array
    {
        $programKeys = array_values(array_unique(array_filter(array_map(static fn (Certification $certification): ?int => $certification->refresher_program_id, $certifications))));
        if ($programKeys === []) {
            return [];
        }
        $programs = Program::query()->whereKey($programKeys)->get()->keyBy('id')->all();
        $next = $this->next->of(array_values($programs));
        $refreshers = [];
        foreach ($certifications as $certification) {
            $program = $certification->refresher_program_id === null ? null : ($programs[$certification->refresher_program_id] ?? null);
            if (! $program instanceof Program) {
                continue;
            }
            $refreshers[$certification->id] = new CertificationRefresher(Reference::of($program), $next[$program->id] ?? null);
        }

        return $refreshers;
    }
}
