<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Enums\RateLimits\SecurityEventKind;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\RateLimits\SecurityEvents;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Psr\Clock\ClockInterface;

/**
 * The alert on a volume far from a key's norm (docs/design.md SEC-28, PRM-12, D105): the one place a
 * key's calls on a day are judged against its own recent days.
 *
 * The day judged is the UTC day just ended. A key's norm is its calls a day over the days of history
 * before it: as many as the setting says, or fewer when its first counted day is later, days with no
 * call counting as none. A key with fewer than {@see IntegrationKeySettings::LEAST_HISTORY_DAYS} days of
 * history is not judged. Its day is far from its norm when its calls pass the factor the setting gives
 * times the norm, and times one call a day when the norm is less, so a key that is nearly never used
 * does not alert on a handful of calls. Only a volume above the norm alerts: a key that falls silent is
 * the quiet of INT-14.
 *
 * Such a day counts a security event of its own kind, `keyUnusualVolume`, subject the key's public id
 * and the day. It is claimed in `key_activity` (`volume_alerted_on`) in the same transaction, so two
 * runs at once, or a run repeated, count it once for that key and day. Revoking the key is a person's
 * step. While the claim's migration is pending nothing is raised.
 */
final readonly class KeyVolumes
{
    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /** PostgreSQL's code for a column that does not exist. */
    private const string UNDEFINED_COLUMN = '42703';

    /**
     * @param  ConnectionInterface  $database  The transaction of each alert.
     * @param  KeyAddresses  $addresses  The calls of each key and day.
     * @param  IntegrationKeyService  $keys  Names each key.
     * @param  SecurityEvents  $events  Counts the alert.
     * @param  WorkingStore  $store  Writes the claim.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private ConnectionInterface $database,
        private KeyAddresses $addresses,
        private IntegrationKeyService $keys,
        private SecurityEvents $events,
        private WorkingStore $store,
        private ClockInterface $clock,
    ) {}

    /**
     * Judge every key that called on the UTC day just ended, and count each one far above its norm.
     *
     * @param  int  $historyDays  How many days before it make a key's norm; at least the least history.
     * @param  int  $factor  How many times its norm a day's calls must pass; at least two.
     * @return int How many keys were counted now.
     *
     * @throws \InvalidArgumentException When the history or the factor is below its least.
     */
    public function raise(int $historyDays, int $factor): int
    {
        if ($historyDays < IntegrationKeySettings::LEAST_HISTORY_DAYS || $factor < IntegrationKeySettings::LEAST_VOLUME_FACTOR) {
            throw new \InvalidArgumentException('A key\'s volume is judged over '.IntegrationKeySettings::LEAST_HISTORY_DAYS.' days at least, by a factor of '.IntegrationKeySettings::LEAST_VOLUME_FACTOR.' at least.');
        }
        $day = CarbonImmutable::instance($this->clock->now())->utc()->startOfDay()->subDay();
        try {
            $days = $this->addresses->dayWithHistory($day, $historyDays);
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_TABLE) {
                return 0;
            }

            throw $exception;
        }
        $raised = 0;
        foreach ($days as $keyDay) {
            if (self::isFarAbove($keyDay['calls'], $keyDay['earlierCalls'], self::historyOf($day, CarbonImmutable::parse($keyDay['firstDay'], 'UTC'), $historyDays), $factor)
                && $this->alert($keyDay['keyRowId'], $day)) {
                $raised++;
            }
        }

        return $raised;
    }

    /**
     * Whether a day's calls are far above the norm of the days before it.
     *
     * @param  int  $calls  The day's calls.
     * @param  int  $earlierCalls  The calls of the days of history.
     * @param  int  $historyDays  How many days of history the key has.
     * @param  int  $factor  The factor.
     */
    public static function isFarAbove(int $calls, int $earlierCalls, int $historyDays, int $factor): bool
    {
        if ($historyDays < IntegrationKeySettings::LEAST_HISTORY_DAYS) {
            return false;
        }

        return $calls > $factor * max($earlierCalls / $historyDays, 1.0);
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
     * @return bool Whether it was counted now; false when that day was claimed already, the key is gone,
     *              or the claim's migration is pending.
     */
    private function alert(int $keyRowId, CarbonImmutable $day): bool
    {
        $key = $this->keys->byRowId($keyRowId);
        if ($key === null) {
            return false;
        }
        $on = $day->format('Y-m-d');
        try {
            return $this->database->transaction(function () use ($key, $on): bool {
                $claimed = $this->store->statement(
                    WorkingTable::KeyActivity,
                    'INSERT INTO key_activity (integration_key_id, last_called_at, quiet_announced_at, volume_alerted_on) VALUES (?, NULL, NULL, ?) '
                    .'ON CONFLICT (integration_key_id) DO UPDATE SET volume_alerted_on = excluded.volume_alerted_on '
                    .'WHERE key_activity.volume_alerted_on IS NULL OR key_activity.volume_alerted_on < excluded.volume_alerted_on',
                    [$key->id, $on],
                ) === 1;
                if ($claimed) {
                    $this->events->countRefusal(SecurityEventKind::KeyUnusualVolume, $key->public_id.' '.$on);
                }

                return $claimed;
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_COLUMN) {
                return false;
            }

            throw $exception;
        }
    }
}
