<?php

declare(strict_types=1);

namespace App\Support\Channels;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The setting of automatic channels (docs/design.md SLK-4, OPS-9): how many people one run removes from
 * one channel at most, so a channel made automatic over a long-standing roll empties of people who no
 * longer qualify over several runs, at a pace the chat service takes.
 */
final class ChannelSettings
{
    /** The setting: how many people one run removes from one channel, at most. */
    public const string REMOVALS_PER_RUN = 'automaticChannelRemovalsPerRun';

    /** The setting's default: half of the fifty removals a minute a chat service documents. */
    public const int DEFAULT_REMOVALS_PER_RUN = 25;

    /** The setting's ceiling: the fifty a minute a chat service documents. */
    public const int MOST_REMOVALS_PER_RUN = 50;

    /**
     * The setting as the settings part declares it.
     */
    public static function declaration(): SettingDeclaration
    {
        return new SettingDeclaration(self::REMOVALS_PER_RUN, SettingType::Integer, self::DEFAULT_REMOVALS_PER_RUN);
    }
}
