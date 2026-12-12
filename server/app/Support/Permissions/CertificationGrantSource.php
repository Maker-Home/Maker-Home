<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Permissions\GrantedWithin;
use App\Models\Certifications\Certification;

/**
 * One certification that gives a person a permission now, as a source beside their roles
 * (docs/design.md PRM-3, PRM-5, PRM-8): the certification, the holding that gives it, and where it gives it.
 */
final readonly class CertificationGrantSource
{
    /**
     * @param  Certification  $certification  The certification.
     * @param  int  $holdingKey  The row key of the person's holding that gives it.
     * @param  GrantedWithin  $within  Where it gives it.
     */
    public function __construct(
        public Certification $certification,
        public int $holdingKey,
        public GrantedWithin $within,
    ) {}

    /**
     * The certifications of some givings of one permission, each once, in the order first met, with where
     * each gives it: everywhere where any of its givings is for every record.
     *
     * @param  list<array{0: Certification, 1: int, 2: ?GrantLimit}>  $grants  Each certification, its holding's row key and the limit it gives under, null for none.
     * @return list<self>
     */
    public static function gathered(array $grants): array
    {
        $kept = [];
        foreach ($grants as [$certification, $holdingKey, $limit]) {
            $within = GrantedWithin::of($limit);
            $already = $kept[$certification->id] ?? null;
            if ($already === null) {
                $kept[$certification->id] = new self($certification, $holdingKey, $within);
            } elseif ($within === GrantedWithin::Everywhere) {
                $kept[$certification->id] = new self($certification, $already->holdingKey, $within);
            }
        }

        return array_values($kept);
    }
}
