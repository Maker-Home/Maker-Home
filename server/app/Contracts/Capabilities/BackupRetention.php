<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\BackupType;

/**
 * The rules of a retention policy, which a backup destination may keep what it holds by (OPS-3, OPS-34):
 * the last backup of each of the last so many days, weeks and months that have one, for each type of backup
 * apart. A backup stays when any one rule keeps it; a day, week (Monday to Sunday) or month with no backup
 * is skipped, not counted; within a period the newest stays. The periods are calendar periods in the time
 * zone given, read from each backup's `storedAt`. A number of 0 switches its rule off, and the newest backup
 * of each type is kept whatever the numbers say.
 *
 * A backup of the stored files that is not whole takes no period: it is kept only while no whole one is
 * newer than it. The newest whole one is always kept. The class is pure: it reads nothing and removes
 * nothing.
 */
final readonly class BackupRetention
{
    /** The format that names a backup's day. */
    private const string DAY = 'Y-m-d';

    /** The format that names a backup's week, Monday to Sunday, by its ISO year and number. */
    private const string WEEK = 'o-W';

    /** The format that names a backup's month. */
    private const string MONTH = 'Y-m';

    /**
     * @param  int  $daily  For how many days that have a backup the last of each is kept, 0 or more.
     * @param  int  $weekly  For how many weeks that have a backup the last of each is kept, 0 or more.
     * @param  int  $monthly  For how many months that have a backup the last of each is kept, 0 or more.
     * @param  \DateTimeZone  $zone  The time zone the periods are counted in: the organization's.
     *
     * @throws \InvalidArgumentException When a number is below 0.
     */
    public function __construct(
        public int $daily,
        public int $weekly,
        public int $monthly,
        public \DateTimeZone $zone,
    ) {
        if ($daily < 0 || $weekly < 0 || $monthly < 0) {
            throw new \InvalidArgumentException('A retention policy keeps 0 or more of each period.');
        }
    }

    /**
     * What the policy removes of what a destination holds: every backup no rule keeps, the newest first.
     *
     * @param  list<StoredBackup>  $held  What the destination holds, in any order.
     * @return list<StoredBackup>
     */
    public function toRemove(array $held): array
    {
        $kept = [];
        foreach (BackupType::cases() as $type) {
            $ofType = self::newestFirst(array_values(array_filter($held, static fn (StoredBackup $backup): bool => $backup->type === $type)));
            if ($ofType === []) {
                continue;
            }
            $kept[$ofType[0]->name] = true;
            $counted = [];
            $wholeSeen = false;
            foreach ($ofType as $backup) {
                if ($backup->whole) {
                    if (! $wholeSeen) {
                        $kept[$backup->name] = true;
                    }
                    $wholeSeen = true;
                    $counted[] = $backup;
                } elseif (! $wholeSeen) {
                    $kept[$backup->name] = true;
                }
            }
            foreach ([[self::DAY, $this->daily], [self::WEEK, $this->weekly], [self::MONTH, $this->monthly]] as [$format, $count]) {
                foreach ($this->lastOfEachPeriod($counted, $format, $count) as $name) {
                    $kept[$name] = true;
                }
            }
        }

        return array_values(array_filter(self::newestFirst($held), static fn (StoredBackup $backup): bool => ! isset($kept[$backup->name])));
    }

    /**
     * The names of the newest backup of each of the last so many periods that have one.
     *
     * @param  list<StoredBackup>  $newestFirst  The backups that take a period, newest first.
     * @param  string  $format  The format that names a backup's period.
     * @param  int  $count  How many periods; 0 keeps none.
     * @return list<string>
     */
    private function lastOfEachPeriod(array $newestFirst, string $format, int $count): array
    {
        $names = [];
        $seen = [];
        foreach ($newestFirst as $backup) {
            if (count($seen) >= $count) {
                break;
            }
            $period = $backup->storedAt->setTimezone($this->zone)->format($format);
            if (! isset($seen[$period])) {
                $seen[$period] = true;
                $names[] = $backup->name;
            }
        }

        return $names;
    }

    /**
     * The backups, the newest first, by when each was stored and then by name.
     *
     * @param  list<StoredBackup>  $backups  The backups.
     * @return list<StoredBackup>
     */
    private static function newestFirst(array $backups): array
    {
        usort($backups, static fn (StoredBackup $one, StoredBackup $other): int => [$other->storedAt, $other->name] <=> [$one->storedAt, $one->name]);

        return $backups;
    }
}
