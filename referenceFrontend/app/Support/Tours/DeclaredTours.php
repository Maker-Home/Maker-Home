<?php

declare(strict_types=1);

namespace App\Support\Tours;

use App\Http\Controllers\Kit\ShowTourParts;
use App\Http\Controllers\Tours\KeepTourTaken;
use App\Support\Admin\Lists\ListBarTour;
use App\Support\Portal\TeachingCardTour;

/**
 * Every guided tour the frontend declares (docs/design.md POR-21), by name, with its version now. The
 * route that keeps a tour as taken ({@see KeepTourTaken}) keeps only a tour
 * named here, at a version from 1 to this one. A new tour adds its line.
 */
final readonly class DeclaredTours
{
    /** Each tour's name and its version now. */
    public const array VERSIONS = [
        ListBarTour::NAME => ListBarTour::VERSION,
        TeachingCardTour::NAME => TeachingCardTour::VERSION,
        ShowTourParts::NAME => ShowTourParts::VERSION,
    ];

    /**
     * Whether a tour of that name is declared, and that version is one it has had.
     *
     * @param  string  $name  The tour's name.
     * @param  int  $version  The version.
     */
    public static function has(string $name, int $version): bool
    {
        $now = self::VERSIONS[$name] ?? null;

        return $now !== null && $version >= 1 && $version <= $now;
    }
}
