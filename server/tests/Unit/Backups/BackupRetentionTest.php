<?php

declare(strict_types=1);

namespace Tests\Unit\Backups;

use App\Contracts\Capabilities\BackupRetention;
use App\Contracts\Capabilities\StoredBackup;
use App\Enums\Integrations\BackupType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rules of a retention policy a destination keeps its backups by (OPS-3): the last backup of each of the last so many days, weeks and months that
 * have one, for each type apart, the newest of a type always kept, and a backup of the stored files that is
 * not whole kept only until a whole one is newer.
 */
final class BackupRetentionTest extends TestCase
{
    /**
     * Each rule alone: backups at hours after a Monday's midnight in UTC, the rule's numbers, and the hours
     * of those kept.
     *
     * @return array<string, array{0: list<int>, 1: array{int, int, int}, 2: list<int>}>
     */
    public static function rules(): array
    {
        return [
            'daily keeps the newest of each day' => [[1, 5, 25, 30], [2, 0, 0], [30, 5]],
            'daily skips days with no backup' => [[1, 49, 121, 217], [3, 0, 0], [217, 121, 49]],
            'weekly keeps the newest of each week, Monday to Sunday' => [[1, 6 * 24 + 23, 7 * 24 + 1, 9 * 24], [0, 2, 0], [9 * 24, 6 * 24 + 23]],
            'weekly skips weeks with no backup' => [[1, 7 * 24 + 1, 21 * 24 + 1, 35 * 24 + 1], [0, 3, 0], [35 * 24 + 1, 21 * 24 + 1, 7 * 24 + 1]],
            'a backup any rule keeps stays' => [[1, 7 * 24 + 1, 8 * 24 + 1, 9 * 24 + 1], [1, 2, 0], [9 * 24 + 1, 1]],
            'with every rule off the newest alone stays' => [[1, 25, 49], [0, 0, 0], [49]],
        ];
    }

    /**
     * @param  list<int>  $hours  The backups, by hours after the Monday.
     * @param  array{int, int, int}  $numbers  Daily, weekly, monthly.
     * @param  list<int>  $kept  The hours of the backups kept.
     */
    #[DataProvider('rules')]
    public function test_each_rule_keeps_the_newest_of_its_periods(array $hours, array $numbers, array $kept): void
    {
        $monday = self::monday();
        $held = array_map(static fn (int $hour): StoredBackup => self::backup("database-{$hour}", BackupType::Database, $monday->modify("+{$hour} hours")), $hours);

        $this->assertEqualsCanonicalizing(array_map(static fn (int $hour): string => "database-{$hour}", $kept), self::kept(new BackupRetention(...$numbers, zone: new \DateTimeZone('UTC')), $held));
    }

    public function test_monthly_keeps_the_newest_of_each_month_that_has_one(): void
    {
        $first = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('first day of this month')->setTime(12, 0);
        $held = [
            self::backup('a', BackupType::Database, $first->modify('-3 months')),
            self::backup('b', BackupType::Database, $first->modify('-1 month')),
            self::backup('c', BackupType::Database, $first->modify('-1 month +3 days')),
            self::backup('d', BackupType::Database, $first),
        ];

        $this->assertEqualsCanonicalizing(['d', 'c', 'a'], self::kept(new BackupRetention(0, 0, 3, new \DateTimeZone('UTC')), $held), 'A month with no backup is skipped; within a month the newest is kept.');
    }

    public function test_each_type_is_kept_apart(): void
    {
        $monday = self::monday();
        $held = [
            self::backup('database-old', BackupType::Database, $monday->modify('+1 hour')),
            self::backup('database-new', BackupType::Database, $monday->modify('+26 hours')),
            self::backup('audit-old', BackupType::AuditTrail, $monday->modify('+2 hours')),
            self::backup('audit-new', BackupType::AuditTrail, $monday->modify('+3 hours')),
        ];

        $removed = (new BackupRetention(1, 0, 0, new \DateTimeZone('UTC')))->toRemove($held);

        $this->assertSame(['audit-old', 'database-old'], array_map(static fn (StoredBackup $backup): string => $backup->name, $removed));
    }

    public function test_a_stored_files_backup_that_is_not_whole_stays_until_a_whole_one_is_newer(): void
    {
        $monday = self::monday();
        $zone = new \DateTimeZone('UTC');
        $older = self::backup('whole-older', BackupType::StoredFiles, $monday->modify('+1 hour'));
        $whole = self::backup('whole', BackupType::StoredFiles, $monday->modify('+25 hours'));
        $broken = [self::backup('broken-1', BackupType::StoredFiles, $monday->modify('+26 hours'), false), self::backup('broken-2', BackupType::StoredFiles, $monday->modify('+49 hours'), false)];

        $this->assertEqualsCanonicalizing(['whole', 'broken-1', 'broken-2'], self::kept(new BackupRetention(1, 0, 0, $zone), [$older, $whole, ...$broken]), 'One not whole takes no day: the whole one of the day it shares is kept, and the older whole one goes.');
        $this->assertEqualsCanonicalizing(['whole', 'broken-1', 'broken-2'], self::kept(new BackupRetention(0, 0, 0, $zone), [$whole, ...$broken]), 'The newest whole one is kept with every rule off.');

        $newer = self::backup('whole-newer', BackupType::StoredFiles, $monday->modify('+73 hours'));

        $this->assertEqualsCanonicalizing(['whole-newer', 'whole'], self::kept(new BackupRetention(7, 0, 0, $zone), [$whole, ...$broken, $newer]), 'Once a whole one is newer, those not whole go.');
    }

    public function test_the_time_zone_decides_the_day(): void
    {
        $monday = self::monday();
        $held = [
            self::backup('noon', BackupType::Database, $monday->modify('+12 hours')),
            self::backup('lateEvening', BackupType::Database, $monday->modify('+23 hours +30 minutes')),
            self::backup('pastMidnight', BackupType::Database, $monday->modify('+24 hours +30 minutes')),
        ];

        $this->assertEqualsCanonicalizing(['pastMidnight', 'lateEvening'], self::kept(new BackupRetention(2, 0, 0, new \DateTimeZone('UTC')), $held));
        $this->assertEqualsCanonicalizing(['pastMidnight', 'noon'], self::kept(new BackupRetention(2, 0, 0, new \DateTimeZone('Asia/Tokyo')), $held), 'Nine hours ahead, the two late ones share a day.');
    }

    public function test_a_number_below_zero_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new BackupRetention(-1, 0, 0, new \DateTimeZone('UTC'));
    }

    /**
     * The names of what a policy keeps of a list.
     *
     * @param  BackupRetention  $policy  The policy.
     * @param  list<StoredBackup>  $held  The list.
     * @return list<string>
     */
    private static function kept(BackupRetention $policy, array $held): array
    {
        $removed = array_map(static fn (StoredBackup $backup): string => $backup->name, $policy->toRemove($held));

        return array_values(array_diff(array_map(static fn (StoredBackup $backup): string => $backup->name, $held), $removed));
    }

    /**
     * Midnight in UTC of the Monday of this week.
     */
    private static function monday(): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('monday this week')->setTime(0, 0);
    }

    /**
     * A backup the destination holds.
     *
     * @param  string  $name  Its name.
     * @param  BackupType  $type  What it holds.
     * @param  \DateTimeImmutable  $storedAt  When it was stored.
     * @param  bool  $whole  Whether it is whole.
     */
    private static function backup(string $name, BackupType $type, \DateTimeImmutable $storedAt, bool $whole = true): StoredBackup
    {
        return new StoredBackup($name, $type, 1, str_repeat('a', 64), $storedAt, '/backups/'.$name, $whole);
    }
}
