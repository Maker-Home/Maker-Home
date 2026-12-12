<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Enums\WorkingTable;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Audit\WorkingStore;
use App\Support\IntegrationKeys\KeyHealthDetails;
use App\Support\IntegrationKeys\StatedClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * When each integration key last called, and whether it has gone quiet (docs/design.md INT-14): the one
 * place both are stamped and told.
 *
 * A call is stamped in the working table `key_activity`, never on the key's record, and at most once
 * every {@see STAMP_EVERY_SECONDS} seconds for a key, so a busy key writes one small row a few times a
 * minute and a call writes no audit entry. What the program that made the call said of itself
 * ({@see StatedClient}) is written by the same statement, so it is as fresh as the stamp and costs no
 * write of its own. A call a frontend makes for the browser that carries a key is stamped and leaves what
 * the key's own program said as it was. A key has gone quiet when it is expected to call at least every so often, is live,
 * and has not called (or, never having called, was made) longer ago than that and the ten seconds a
 * stamp may lag the call it records. Quiet is derived when asked, from the stamp, and
 * {@see quietCondition()} is the one statement of it: the list's filter, each answer and the daily
 * announcement all read it, so they cannot disagree. Hardware is offline by the same lag (R589).
 */
final readonly class KeyHealth
{
    /** The fewest seconds between two stamps of one key. */
    public const int STAMP_EVERY_SECONDS = 10;

    /** When a key last called, read beside the key's row. */
    private const string LAST_CALLED_SQL = '(SELECT key_activity.last_used_at FROM key_activity WHERE key_activity.integration_key_id = integration_keys.id)';

    /** The name the program that made a key's last stamped call stated, read beside the key's row. */
    private const string CLIENT_NAME_SQL = '(SELECT key_activity.client_name FROM key_activity WHERE key_activity.integration_key_id = integration_keys.id)';

    /** The version that program stated, read beside the key's row. */
    private const string CLIENT_VERSION_SQL = '(SELECT key_activity.client_version FROM key_activity WHERE key_activity.integration_key_id = integration_keys.id)';

    /**
     * @param  WorkingStore  $store  Writes and reads the stamps.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private WorkingStore $store,
        private ClockInterface $clock,
    ) {}

    /**
     * Stamp a call of a key now, with what its caller said of itself, unless it was stamped in the last
     * ten seconds. Inside them the update matches no row and so locks none, and only a key's first call
     * makes its row.
     *
     * @param  IntegrationKey  $key  The key that called.
     * @param  ?StatedClient  $client  What the call said of itself; null where it said nothing that fits.
     */
    public function stamp(IntegrationKey $key, ?StatedClient $client): void
    {
        $now = $this->now();
        $at = $now->format(IntegrationKey::MOMENT_FORMAT);
        $stamped = $this->store->statement(
            WorkingTable::KeyActivity,
            'UPDATE key_activity SET last_used_at = ?, client_name = ?, client_version = ? WHERE integration_key_id = ? AND (last_used_at IS NULL OR last_used_at <= ?)',
            [$at, $client?->name, $client?->version, $key->id, $now->subSeconds(self::STAMP_EVERY_SECONDS)->format(IntegrationKey::MOMENT_FORMAT)],
        );
        if ($stamped === 0) {
            $this->firstStamp($key, $at, $client);
        }
    }

    /**
     * Stamp a call of a key now that its own program did not make, as a frontend's call for the browser
     * that carries the key (docs/design.md HW-13), leaving what the key's program last said of itself as
     * it was, unless it was stamped in the last ten seconds.
     *
     * @param  IntegrationKey  $key  The key that called.
     */
    public function stampKeepingClient(IntegrationKey $key): void
    {
        $now = $this->now();
        $at = $now->format(IntegrationKey::MOMENT_FORMAT);
        $stamped = $this->store->statement(
            WorkingTable::KeyActivity,
            'UPDATE key_activity SET last_used_at = ? WHERE integration_key_id = ? AND (last_used_at IS NULL OR last_used_at <= ?)',
            [$at, $key->id, $now->subSeconds(self::STAMP_EVERY_SECONDS)->format(IntegrationKey::MOMENT_FORMAT)],
        );
        if ($stamped === 0) {
            $this->firstStamp($key, $at, null);
        }
    }

    /**
     * When each key last called, whether it is quiet now, and what its last stamped call said of itself.
     *
     * @param  list<IntegrationKey>  $keys  The keys.
     * @return array<int, KeyHealthDetails> By the key's row key.
     */
    public function of(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        [$quietSql, $bindings] = $this->quietCondition();
        $rows = IntegrationKey::query()->whereIn('id', array_map(static fn (IntegrationKey $key): int => $key->id, $keys))
            ->select('id')
            ->selectRaw(self::LAST_CALLED_SQL.' AS last_used_at')
            ->selectRaw("({$quietSql}) AS quiet", $bindings)
            ->selectRaw(self::CLIENT_NAME_SQL.' AS client_name')
            ->selectRaw(self::CLIENT_VERSION_SQL.' AS client_version')
            ->toBase()->get();
        $details = [];
        foreach ($rows as $row) {
            /** @var object{id: int|string, last_used_at: ?string, quiet: bool|string|null, client_name: ?string, client_version: ?string} $row */
            $details[(int) $row->id] = new KeyHealthDetails(
                $row->last_used_at === null ? null : CarbonImmutable::parse($row->last_used_at)->utc(),
                $row->quiet === true || $row->quiet === 't',
                $row->client_name,
                $row->client_version,
            );
        }

        return $details;
    }

    /**
     * The facts of one key.
     *
     * @param  IntegrationKey  $key  The key.
     */
    public function ofOne(IntegrationKey $key): KeyHealthDetails
    {
        return $this->of([$key])[$key->id] ?? new KeyHealthDetails(null, false);
    }

    /**
     * The moment a key's going quiet began, as SQL over `integration_keys`: its last call, or its making
     * where it never called, and the time it was expected to call within. It is what {@see of()} answers
     * a quiet key's facts from, so a list ordered by it agrees with them.
     *
     * @return literal-string
     */
    public function quietSinceSql(): string
    {
        return '(COALESCE('.self::LAST_CALLED_SQL.', integration_keys.created_at) + integration_keys.heartbeat_interval_seconds * INTERVAL \'1 second\')';
    }

    /**
     * Limit a query over the keys to those that are, or are not, quiet now.
     *
     * @param  Builder<IntegrationKey>  $query  The query.
     * @param  bool  $quiet  Which.
     * @return Builder<IntegrationKey>
     */
    public function whereQuiet(Builder $query, bool $quiet): Builder
    {
        [$sql, $bindings] = $this->quietCondition();

        return $quiet ? $query->whereRaw("({$sql})", $bindings) : $query->whereRaw("NOT ({$sql})", $bindings);
    }

    /**
     * When a key's going quiet was announced and not yet answered by a heard, if it was.
     *
     * @param  IntegrationKey  $key  The key.
     */
    public function quietAnnouncedAt(IntegrationKey $key): ?CarbonImmutable
    {
        $at = $this->store->table(WorkingTable::KeyActivity)->where('integration_key_id', $key->id)->value('quiet_announced_at');

        return is_string($at) ? CarbonImmutable::parse($at)->utc() : null;
    }

    /**
     * Claim the announcement that a key has gone quiet, at a moment: true only for the one caller that
     * finds it not claimed.
     *
     * @param  IntegrationKey  $key  The key.
     * @param  CarbonImmutable  $at  The moment of the claim.
     */
    public function claimQuiet(IntegrationKey $key, CarbonImmutable $at): bool
    {
        return $this->store->statement(
            WorkingTable::KeyActivity,
            'INSERT INTO key_activity (integration_key_id, last_used_at, quiet_announced_at) VALUES (?, NULL, ?) '
            .'ON CONFLICT (integration_key_id) DO UPDATE SET quiet_announced_at = excluded.quiet_announced_at '
            .'WHERE key_activity.quiet_announced_at IS NULL',
            [$key->id, $at->format(IntegrationKey::MOMENT_FORMAT)],
        ) === 1;
    }

    /**
     * Release the claim of a quiet key, made at a moment: true only for the one caller that finds that
     * claim still there.
     *
     * @param  IntegrationKey  $key  The key.
     * @param  CarbonImmutable  $claimedAt  When the claim was made.
     */
    public function releaseQuiet(IntegrationKey $key, CarbonImmutable $claimedAt): bool
    {
        return $this->store->write(WorkingTable::KeyActivity, static fn (QueryBuilder $table): int => $table
            ->where('integration_key_id', $key->id)
            ->where('quiet_announced_at', $claimedAt->format(IntegrationKey::MOMENT_FORMAT))
            ->update(['quiet_announced_at' => null])) === 1;
    }

    /**
     * The keys whose going quiet was announced and not yet answered.
     *
     * @return list<int> Their row keys.
     */
    public function announcedQuiet(): array
    {
        return array_values(array_map(intval(...), $this->store->table(WorkingTable::KeyActivity)->whereNotNull('quiet_announced_at')->orderBy('integration_key_id')->pluck('integration_key_id')->all()));
    }

    /**
     * Whether a key is quiet, as SQL over a row of `integration_keys`, and its values.
     *
     * @return array{0: literal-string, 1: list<string>}
     */
    private function quietCondition(): array
    {
        $now = $this->now()->format(IntegrationKey::MOMENT_FORMAT);

        return [
            'integration_keys.heartbeat_interval_seconds IS NOT NULL AND integration_keys.revoked_at IS NULL '
            .'AND (integration_keys.expires_at IS NULL OR integration_keys.expires_at > ?::timestamptz) '
            .'AND COALESCE('.self::LAST_CALLED_SQL.', integration_keys.created_at) '
            .'+ make_interval(secs => integration_keys.heartbeat_interval_seconds + '.self::STAMP_EVERY_SECONDS.') < ?::timestamptz',
            [$now, $now],
        ];
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }

    /**
     * Make a key's row at its first call; a row that is there is left as it is.
     *
     * @param  IntegrationKey  $key  The key that called.
     * @param  string  $at  The moment of the call, as the table keeps it.
     * @param  ?StatedClient  $client  What the call said of itself; null where it said nothing that fits.
     */
    private function firstStamp(IntegrationKey $key, string $at, ?StatedClient $client): void
    {
        $this->store->statement(
            WorkingTable::KeyActivity,
            'INSERT INTO key_activity (integration_key_id, last_used_at, quiet_announced_at, client_name, client_version) VALUES (?, ?, NULL, ?, ?) ON CONFLICT (integration_key_id) DO NOTHING',
            [$key->id, $at, $client?->name, $client?->version],
        );
    }
}
