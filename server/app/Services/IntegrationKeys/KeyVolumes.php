<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Enums\RateLimits\SecurityEventType;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\RateLimits\SecurityAlerts;
use App\Services\RateLimits\SecurityEvents;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Psr\Clock\ClockInterface;

/**
 * The alert on a volume far from a key's norm (docs/design.md SEC-28, PRM-12, D105): the one place a
 * key's calls on a day are judged against its own recent days.
 *
 * Each run judges every complete UTC day of the {@see CATCH_UP_DAYS} before today, oldest first, so a day
 * on which the job did not run, or a run that stopped part way, is judged by the next run. A day is
 * judged against the days of history before it: as many as the setting says, or fewer when the key's
 * first counted day is later. A key with fewer than {@see IntegrationKeySettings::LEAST_HISTORY_DAYS} days
 * of history is not judged. Its norm is its calls on the days of that history that had a call, a day
 * each, so a key that runs once a fortnight is held to its own runs and not to the empty days between.
 * Where no day of that history had a call, as for a key that runs once a month, its norm is its calls on
 * its newest earlier day that had one, among the rows the purge keeps, so it is held to its last run.
 * Its day is far from its norm when its calls pass the factor the setting gives times the norm, and times
 * one call a day when the norm is less, so a key that is nearly never used does not alert on a handful of
 * calls. Only a volume above the norm alerts: a key that falls silent is the quiet of INT-14.
 *
 * Such a day counts a security event of its own type, `keyUnusualVolume`, subject the key's public id
 * and the day, which the security events queue gives a system admin as an item about that key
 * ({@see SecurityAlerts}). It is claimed in `key_activity` (`volume_alerted_on`) in the same transaction,
 * and a claim is taken only for a day later than the last one claimed, so two runs at once, or a run
 * repeated, or a day judged again, count it once for that key and day. Revoking the key is a person's
 * step. While the claim's migration is pending nothing is raised.
 */
final readonly class KeyVolumes
{
    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /** PostgreSQL's code for a column that does not exist. */
    private const string UNDEFINED_COLUMN = '42703';

    /**
     * How many complete days before today each run judges. The rows those days are judged from are kept
     * that much longer than the history ({@see daysKept()}).
     */
    public const int CATCH_UP_DAYS = 7;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each alert. Its default connection is asked at each call.
     * @param  KeyAddresses  $addresses  The calls of each key and day.
     * @param  IntegrationKeyService  $keys  Names each key.
     * @param  SecurityEvents  $events  Counts the alert.
     * @param  WorkingStore  $store  Writes the claim.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private KeyAddresses $addresses,
        private IntegrationKeyService $keys,
        private SecurityEvents $events,
        private WorkingStore $store,
        private ClockInterface $clock,
    ) {}

    /**
     * Judge every key that called on each of the complete days before today that a run judges, the oldest
     * day first, and count each one far above its norm.
     *
     * @param  int  $historyDays  How many days before it make a key's norm; at least the least history.
     * @param  int  $factor  How many times its norm a day's calls must pass; at least two.
     * @return list<array{integrationKeyId: string, day: string}> Each key and day counted now, the day as `Y-m-d`.
     *
     * @throws \InvalidArgumentException When the history or the factor is below its least.
     */
    public function raise(int $historyDays, int $factor): array
    {
        if ($historyDays < IntegrationKeySettings::LEAST_HISTORY_DAYS || $factor < IntegrationKeySettings::LEAST_VOLUME_FACTOR) {
            throw new \InvalidArgumentException('A key\'s volume is judged over '.IntegrationKeySettings::LEAST_HISTORY_DAYS.' days at least, by a factor of '.IntegrationKeySettings::LEAST_VOLUME_FACTOR.' at least.');
        }
        $today = CarbonImmutable::instance($this->clock->now())->utc()->startOfDay();
        $raised = [];
        for ($back = self::CATCH_UP_DAYS; $back >= 1; $back--) {
            $day = $today->subDays($back);
            try {
                $days = $this->addresses->dayWithHistory($day, $historyDays);
            } catch (QueryException $exception) {
                if ($exception->getCode() === self::UNDEFINED_TABLE) {
                    return [];
                }

                throw $exception;
            }
            foreach ($days as $keyDay) {
                $history = self::historyOf($day, CarbonImmutable::parse($keyDay['firstDay'], 'UTC'), $historyDays);
                if (! self::isFarAbove($keyDay['calls'], $keyDay['earlierCalls'], $keyDay['earlierDays'], $history, $factor, $keyDay['lastEarlierCalls'])) {
                    continue;
                }
                $counted = $this->alert($keyDay['keyRowId'], $day);
                if ($counted !== null) {
                    $raised[] = ['integrationKeyId' => $counted, 'day' => $day->format('Y-m-d')];
                }
            }
        }

        return $raised;
    }

    /**
     * How many days the rows of a key's calls must be kept for the alert to read every day it judges with
     * its whole history: the purge keeps at least this many, whatever its own setting says.
     *
     * @param  int  $historyDays  The days of history the setting gives.
     */
    public static function daysKept(int $historyDays): int
    {
        return $historyDays + self::CATCH_UP_DAYS;
    }

    /**
     * Whether a day's calls are far above the norm of the days before it: the calls of its days of
     * history that had a call, a day each, or where none had one, the calls of its newest earlier day
     * that had one.
     *
     * @param  int  $calls  The day's calls.
     * @param  int  $earlierCalls  The calls of the days of history.
     * @param  int  $earlierDays  How many of the days of history had a call.
     * @param  int  $historyDays  How many days of history the key has.
     * @param  int  $factor  The factor.
     * @param  int  $lastEarlierCalls  The calls of its newest earlier day that had one; 0 for none.
     */
    public static function isFarAbove(int $calls, int $earlierCalls, int $earlierDays, int $historyDays, int $factor, int $lastEarlierCalls): bool
    {
        if ($historyDays < IntegrationKeySettings::LEAST_HISTORY_DAYS) {
            return false;
        }
        $norm = $earlierDays > 0 ? $earlierCalls / $earlierDays : (float) $lastEarlierCalls;

        return $calls > $factor * max($norm, 1.0);
    }

    /**
     * How many days of history a key has before the day judged: from its first counted day, and no
     * more than the setting's.
     *
     * @param  CarbonImmutable  $day  The day judged, at its start.
     * @param  CarbonImmutable  $firstDay  The first day of the key's rows before it, or the day itself.
     * @param  int  $historyDays  The setting's days.
     */
    private static function historyOf(CarbonImmutable $day, CarbonImmutable $firstDay, int $historyDays): int
    {
        return min($historyDays, max(0, (int) $firstDay->startOfDay()->diffInDays($day, false)));
    }

    /**
     * Claim the day for a key and count its event, in one transaction.
     *
     * @param  int  $keyRowId  The key's row key.
     * @param  CarbonImmutable  $day  The day judged.
     * @return ?string The key's public id when it was counted now; null when that day, or a later one, was
     *                 claimed already, the key is gone, or the claim's migration is pending.
     */
    private function alert(int $keyRowId, CarbonImmutable $day): ?string
    {
        $key = $this->keys->byRowId($keyRowId);
        if ($key === null) {
            return null;
        }
        $on = $day->format('Y-m-d');
        try {
            $claimed = $this->connections->connection()->transaction(function () use ($key, $on): bool {
                $claimed = $this->store->statement(
                    WorkingTable::KeyActivity,
                    'INSERT INTO key_activity (integration_key_id, last_used_at, quiet_announced_at, volume_alerted_on) VALUES (?, NULL, NULL, ?) '
                    .'ON CONFLICT (integration_key_id) DO UPDATE SET volume_alerted_on = excluded.volume_alerted_on '
                    .'WHERE key_activity.volume_alerted_on IS NULL OR key_activity.volume_alerted_on < excluded.volume_alerted_on',
                    [$key->id, $on],
                ) === 1;
                if ($claimed) {
                    $this->events->countRefusal(SecurityEventType::KeyUnusualVolume, $key->public_id.' '.$on);
                }

                return $claimed;
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_COLUMN) {
                return null;
            }

            throw $exception;
        }

        return $claimed ? $key->public_id : null;
    }
}
