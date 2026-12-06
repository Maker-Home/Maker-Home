<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\MigrationState;
use App\ApiClient\MigrationStepsState;
use App\ApiClient\MigrationStepState;
use App\Enums\Tone;

/**
 * The words of the System status page (docs/design.md ADM-17): where a migration stands, how its
 * deferred steps stand as a whole and each step, which the list's bar offers as its choices and each
 * row's badge reads, a number, a count with its noun, and a size on disk in the units the Backups page shows. A
 * state a newer server sends that this frontend does not know is read as its key in words
 * ({@see Words::of()}).
 */
final class SystemWords
{
    /**
     * Whether a migration has applied or waits.
     *
     * @param  MigrationState|string  $state  The state, as the API answers it.
     */
    public static function migrationState(MigrationState|string $state): string
    {
        return match (is_string($state) ? (MigrationState::tryFrom($state) ?? $state) : $state) {
            MigrationState::Applied => 'Applied',
            MigrationState::Waiting => 'Waiting',
            default => Words::of($state),
        };
    }

    /**
     * How a migration's deferred steps stand as a whole.
     *
     * @param  MigrationStepsState|string  $state  The state, as the API answers it.
     */
    public static function stepsState(MigrationStepsState|string $state): string
    {
        return match (is_string($state) ? (MigrationStepsState::tryFrom($state) ?? $state) : $state) {
            MigrationStepsState::Waiting => 'Waiting',
            MigrationStepsState::Running => 'Running',
            MigrationStepsState::Succeeded => 'Succeeded',
            MigrationStepsState::Failed => 'Failed',
            default => Words::of($state),
        };
    }

    /**
     * Where one deferred step stands.
     *
     * @param  MigrationStepState|string  $state  The state, as the API answers it.
     */
    public static function stepState(MigrationStepState|string $state): string
    {
        return match (is_string($state) ? (MigrationStepState::tryFrom($state) ?? $state) : $state) {
            MigrationStepState::Waiting => 'Waiting',
            MigrationStepState::Running => 'Running',
            MigrationStepState::Succeeded => 'Succeeded',
            MigrationStepState::Failed => 'Failed',
            MigrationStepState::Interrupted => 'Interrupted',
            default => Words::of($state),
        };
    }

    /**
     * The tone of a state, by its value: success for done, danger for failed or cut off, info for
     * running, grey for waiting.
     *
     * @param  \BackedEnum|string  $state  The state, as the API answers it.
     */
    public static function tone(\BackedEnum|string $state): Tone
    {
        return match (is_string($state) ? $state : (string) $state->value) {
            'applied', 'succeeded' => Tone::Success,
            'failed', 'interrupted' => Tone::Danger,
            'running' => Tone::Info,
            default => Tone::Neutral,
        };
    }

    /**
     * A number as a page shows it, with a comma between each three figures: `12,480`, or `1.5` with one
     * decimal. The one way a view writes a number that is no money and no moment.
     *
     * @param  int|float  $number  The number.
     * @param  int  $decimals  How many figures after the point.
     */
    public static function number(int|float $number, int $decimals = 0): string
    {
        return number_format($number, $decimals);
    }

    /**
     * A count with its noun, the one form for one and the other for any other number.
     *
     * @param  int  $count  The count.
     * @param  string  $one  The noun for one.
     * @param  string  $many  The noun for any other number.
     */
    public static function count(int $count, string $one, string $many): string
    {
        return self::number($count).' '.($count === 1 ? $one : $many);
    }

    /**
     * A size on disk in the units a person reads, as the Backups page shows a backup's size.
     *
     * @param  int  $bytes  The size.
     */
    public static function size(int $bytes): string
    {
        return match (true) {
            $bytes >= 1_073_741_824 => self::number($bytes / 1_073_741_824, 1).' GB',
            $bytes >= 1_048_576 => self::number($bytes / 1_048_576, 1).' MB',
            $bytes >= 1024 => self::number($bytes / 1024, 1).' KB',
            default => self::number($bytes).' bytes',
        };
    }
}
