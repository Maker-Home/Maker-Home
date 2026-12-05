<?php

declare(strict_types=1);

namespace App\Support\Feedback;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the Feedback part (docs/design.md ADM-19): whether a frontend draws the Feedback button,
 * and how long a closed feedback report keeps its screenshot and recording, which are deleted this many
 * days after the report was closed while the report itself is kept.
 */
final class FeedbackSettings
{
    /** How many days after a report is closed its screenshot and recording are deleted. */
    public const string FILE_KEEP_DAYS = 'feedbackFileKeepDays';

    /** The days until the setting is changed. */
    public const int DEFAULT_FILE_KEEP_DAYS = 180;

    /** Whether a frontend draws the Feedback button. `readOrganization` carries it. */
    public const string BUTTON = 'feedbackButton';

    /**
     * The settings, as they are declared.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::FILE_KEEP_DAYS, SettingType::Integer, self::DEFAULT_FILE_KEEP_DAYS),
            new SettingDeclaration(self::BUTTON, SettingType::Boolean, true),
        ];
    }
}
