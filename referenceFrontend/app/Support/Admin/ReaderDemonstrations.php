<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * The demonstrations the reference reader knows, each by its name and a plain title (docs/design.md
 * R576, D240): the suggestions the Hardware page offers when an admin puts a reader in a demonstration.
 * They are the reference reader's own, not the server's: the server keeps any name of the right shape
 * and knows none of them, and another reader may know others, so the form takes any name as well.
 */
final readonly class ReaderDemonstrations
{
    /** Each demonstration the reference reader plays, by its name, with its title. */
    public const array SUGGESTED = [
        'frontDoor' => 'Front door',
        'laserFree' => 'Laser cutter',
        'laserNeedsClass' => 'Laser, class needed',
        'printer' => '3D printer',
        'classInSession' => 'Class in session',
        'laserOutOfService' => 'Laser out of service',
    ];

    /**
     * A demonstration's title where the reference reader knows it; its name where it does not.
     *
     * @param  string  $name  The demonstration's name, as the server keeps it.
     */
    public static function titleOf(string $name): string
    {
        return self::SUGGESTED[$name] ?? $name;
    }
}
