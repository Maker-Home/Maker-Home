<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The registrations part's setting (docs/design.md AGR-4, EVT-12): which agreement is the waiver an event
 * asks, by the key an admin gave it. Until one is named, an event that asks the waiver takes no
 * registration, since nobody could be shown to have signed it.
 */
final readonly class RegistrationSettings
{
    /** The key of the agreement that is the waiver an event asks; empty for none named yet. */
    public const string WAIVER_AGREEMENT = 'eventWaiverAgreement';

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [new SettingDeclaration(self::WAIVER_AGREEMENT, SettingType::Text, '')];
    }
}
