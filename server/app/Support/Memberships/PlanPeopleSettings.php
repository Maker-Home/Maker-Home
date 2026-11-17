<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of a plan's other people (docs/design.md MEM-2, D271): how long an invitation to take a place
 * on a plan waits for its answer, and so holds that place, from when it was last sent.
 */
final readonly class PlanPeopleSettings
{
    /** How many seconds an invitation waits for its answer from when it was last sent. */
    public const string INVITATION_SECONDS = 'membershipInvitationSeconds';

    /** The default: fourteen days. */
    public const int DEFAULT_INVITATION_SECONDS = 1_209_600;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::INVITATION_SECONDS, SettingType::Integer, self::DEFAULT_INVITATION_SECONDS),
        ];
    }
}
