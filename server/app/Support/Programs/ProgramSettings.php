<?php

declare(strict_types=1);

namespace App\Support\Programs;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The programs part's settings (docs/design.md EVT-41, CERT-11): how many active instructors a program not
 * retired may have and still need more, which starts at one, so a program with one active instructor or
 * none needs more.
 */
final readonly class ProgramSettings
{
    /** A program not retired needs more instructors while its active instructors number this or fewer. */
    public const string NEEDS_MORE_INSTRUCTORS_THRESHOLD = 'needsMoreInstructorsThreshold';

    /**
     * The declarations, each with the value it starts at.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::NEEDS_MORE_INSTRUCTORS_THRESHOLD, SettingType::Integer, 1),
        ];
    }
}
