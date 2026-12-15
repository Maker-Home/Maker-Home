<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Contracts\Access\AccessCertifications;
use App\Models\Certifications\Certification;

/**
 * What a place asks of whoever comes in, by certification (docs/design.md CERT-2, ACC-2 step 7): what the
 * tool lists, where the place is a tool, and what each area on the way asks, the top first, the place
 * itself included where it is an area. Read at the check through {@see AccessCertifications}; nothing of
 * it is kept (P6).
 */
final readonly class PlaceCertifications
{
    /** The most certifications named as those any one of which would do at one area. */
    public const int MOST_CHOICES = 25;

    /**
     * @param  list<Certification>  $tool  What the tool lists, by name, each with its programs read; empty at an area.
     * @param  list<AreaCertifications>  $areas  Each area on the way, the top first.
     */
    public function __construct(
        public array $tool,
        public array $areas,
    ) {}

    /**
     * Every certification it names, by row key, each once.
     *
     * @return list<int>
     */
    public function keys(): array
    {
        $keys = array_map(static fn (Certification $certification): int => $certification->id, $this->tool);
        foreach ($this->areas as $area) {
            array_push($keys, ...array_map(static fn (Certification $certification): int => $certification->id, $area->required), ...$area->inside);
        }

        return array_values(array_unique($keys));
    }
}
