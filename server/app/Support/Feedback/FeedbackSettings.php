<?php

declare(strict_types=1);

namespace App\Support\Feedback;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The setting of how long a closed feedback report keeps its screenshot and recording (docs/design.md
 * ADM-19): they are deleted this many days after the report was closed, and the report itself is kept.
 */
final class FeedbackSettings
{
    /** How many days after a report is closed its screenshot and recording are deleted. */
    public const string FILE_KEEP_DAYS = 'feedbackFileKeepDays';

    /** The days until the setting is changed. */
    public const int DEFAULT_FILE_KEEP_DAYS = 180;

    /**
     * The setting, as it is declared.
     */
    public static function declaration(): SettingDeclaration
    {
        return new SettingDeclaration(self::FILE_KEEP_DAYS, SettingType::Integer, self::DEFAULT_FILE_KEEP_DAYS);
    }
}
