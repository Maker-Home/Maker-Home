<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Contracts\DatabaseHostDisk;
use App\Contracts\SettingsReader;
use App\Support\Database\ByteSize;
use App\Support\Database\DeferredStep;
use App\Support\Database\DiskCheck;

/**
 * The disk guard of deferred migration steps (docs/design.md OPS-11): it fails closed.
 *
 * Free space is what the database host reports ({@see DatabaseHostDisk}), never an estimate. What a run
 * needs is the largest `needsFreeBytes` across the migration's steps, since they run one at a time, on
 * top of the standing margin, the setting `databaseDiskMarginBytes`: the floor never spent, kept for the
 * day's own growth. The steps may run only when the free space above the margin is at least that. A
 * figure that cannot be read refuses the run, and so does a disk that cannot be measured.
 */
final readonly class DiskGuard
{
    /** The setting that holds the standing margin, in bytes. */
    public const string MARGIN_SETTING = 'databaseDiskMarginBytes';

    /** The margin until a setting is stored: 5 GB. */
    public const int DEFAULT_MARGIN_BYTES = 5368709120;

    /**
     * @param  DatabaseHostDisk  $disk  The database host's own report of its free disk.
     * @param  SettingsReader  $settings  Where the margin is read.
     */
    public function __construct(
        private DatabaseHostDisk $disk,
        private SettingsReader $settings,
    ) {}

    /**
     * Whether a migration's steps may run now.
     *
     * @param  list<DeferredStep>  $steps  The migration's deferred steps.
     * @param  string  $label  What is asking, for the reason, such as the migration's name.
     */
    public function check(array $steps, string $label): DiskCheck
    {
        try {
            $needed = $this->neededBytes($steps);
        } catch (\InvalidArgumentException $failure) {
            return new DiskCheck(false, "Refused {$label}: a free disk figure cannot be read: {$failure->getMessage()}", null, null);
        }
        $measurement = $this->disk->measure();
        if ($measurement->freeBytes === null) {
            return new DiskCheck(false, "Refused {$label}: the database host's free disk is unknown: {$measurement->detail}", null, $needed);
        }
        $margin = $this->marginBytes();
        $free = $measurement->freeBytes - $margin;
        $figures = ByteSize::format($measurement->freeBytes).' free on '.$measurement->detail.', margin '.ByteSize::format($margin);
        if ($free < $needed) {
            return new DiskCheck(false, "Refused {$label}: ".ByteSize::format($free).' free above the margin, and it needs '
                .ByteSize::format($needed)." ({$figures}).", $free, $needed);
        }

        return new DiskCheck(true, ByteSize::format($free).' free above the margin, and '.$label.' needs '
            .ByteSize::format($needed)." ({$figures}).", $free, $needed);
    }

    /**
     * The largest free disk figure across the steps; 0 when none declares one.
     *
     * @param  list<DeferredStep>  $steps  The steps.
     *
     * @throws \InvalidArgumentException When a figure cannot be read; the message names the step.
     */
    public function neededBytes(array $steps): int
    {
        $needed = 0;
        foreach ($steps as $position => $step) {
            if ($step->needsFreeBytes === null) {
                continue;
            }
            try {
                $needed = max($needed, ByteSize::parse($step->needsFreeBytes));
            } catch (\InvalidArgumentException $failure) {
                throw new \InvalidArgumentException('step '.($position + 1).' ('.$step->description.'): '.$failure->getMessage(), 0, $failure);
            }
        }

        return $needed;
    }

    /**
     * The database host's free disk now, for a person to read.
     */
    public function describe(): string
    {
        $measurement = $this->disk->measure();
        if ($measurement->freeBytes === null) {
            return 'The database host\'s free disk is unknown: '.$measurement->detail;
        }

        return 'The database host has '.ByteSize::format($measurement->freeBytes).' free on '.$measurement->detail
            .', of which '.ByteSize::format($measurement->freeBytes - $this->marginBytes()).' above the margin of '
            .ByteSize::format($this->marginBytes()).'.';
    }

    /**
     * The standing margin in bytes; a negative setting counts as none.
     */
    public function marginBytes(): int
    {
        return max(0, $this->settings->integer(self::MARGIN_SETTING));
    }
}
