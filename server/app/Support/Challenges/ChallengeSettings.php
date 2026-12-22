<?php

declare(strict_types=1);

namespace App\Support\Challenges;

use App\Enums\Integrations\Capability;
use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the challenge on public forms (docs/design.md SEC-15): which challenge plugin every
 * public sign-in step and checkout is asked through.
 */
final readonly class ChallengeSettings
{
    /**
     * The id of the challenge plugin every public sign-in step and checkout is asked through. Empty means
     * the one challenge plugin in use, when there is exactly one.
     */
    public const string PLUGIN = 'challengePlugin';

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::PLUGIN, SettingType::Text, '', pluginCapability: Capability::ChallengeInterface),
        ];
    }
}
