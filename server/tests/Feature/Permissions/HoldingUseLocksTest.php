<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Permission;
use App\Enums\Permissions\HoldingType;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\Permissions\HoldingUses;
use App\Services\Permissions\PermissionFunction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Permissions\ConcurrentStamp;
use Tests\Support\TestClock;

/**
 * Two calls of one holder at once, each stamping the holding that allowed it (docs/design.md PRM-8): a call
 * holds no lock on a holding while its transaction is open, its stamp written once it commits; a stamp under
 * an hour old is left without a lock, so a call never waits on another call's hold of the holding; and a
 * stamp of several holdings takes their rows in order of row key, so two calls that stamp two holdings in
 * opposite orders never wait on each other reversed, for roles given and certifications held alike. The test drives the second call's connection as a
 * connection of its own, and the stamp of several holdings in a process of its own.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class HoldingUseLocksTest extends CertificationSourcesTestCase
{
    /** The permissions every certification of the test carries. */
    private const array CARRIED = [Permission::MembersPersonIdentify, Permission::MembersPersonListView];

    public function test_a_call_s_open_transaction_holds_no_lock_on_the_holding_it_used_and_its_stamp_is_written_once_it_commits(): void
    {
        [$holder] = $this->signedIn();
        $holding = $this->grantTo($holder, $this->carrying(self::CARRIED));
        $old = $this->stampedAt(HoldingType::CertificationHolding, $holding->id, now()->toImmutable()->subHours(2));
        $other = $this->connection();
        $caller = $this->callerNow($holder);
        $answers = $this->freshAnswers();

        DB::transaction(function () use ($caller, $answers, $holding, $other, $old): void {
            $this->assertTrue($answers->checkOperation($caller, Permission::MembersPersonListView));
            $other->beginTransaction();
            $locked = $other->prepare('SELECT certification_holding_id FROM certification_holding_uses WHERE certification_holding_id = ? FOR UPDATE NOWAIT');
            $locked->execute([$holding->id]);
            $this->assertSame($holding->id, (int) $locked->fetchColumn(), 'Another call takes the holding at once while this call is open.');
            $other->rollBack();
            $this->assertSame($old, $this->stampOf(HoldingType::CertificationHolding, $holding->id), 'Nothing is stamped before the call commits.');
        });

        $this->assertNotSame($old, $this->stampOf(HoldingType::CertificationHolding, $holding->id), 'The stamp is written once the call commits.');
    }

    public function test_a_stamp_under_an_hour_old_is_left_without_waiting_on_another_call_that_holds_the_holding(): void
    {
        [$holder] = $this->signedIn();
        $holding = $this->grantTo($holder, $this->carrying(self::CARRIED));
        $recent = $this->stampedAt(HoldingType::CertificationHolding, $holding->id, now()->toImmutable()->subMinutes(10));
        $other = $this->connection();
        $other->beginTransaction();
        $caller = $this->callerNow($holder);
        $answers = $this->freshAnswers();
        $other->prepare('SELECT certification_holding_id FROM certification_holding_uses WHERE certification_holding_id = ? FOR UPDATE')->execute([$holding->id]);

        try {
            DB::statement("SET lock_timeout = '2s'");
            $this->assertTrue($answers->checkOperation($caller, Permission::MembersPersonListView));
        } finally {
            DB::statement('RESET lock_timeout');
            $other->rollBack();
        }

        $this->assertSame($recent, $this->stampOf(HoldingType::CertificationHolding, $holding->id));
    }

    public function test_a_stamp_of_several_certifications_held_takes_their_rows_in_order_of_row_key_whatever_order_it_is_given(): void
    {
        [$holder] = $this->signedIn();
        $first = $this->grantTo($holder, $this->carrying(self::CARRIED))->id;
        $second = $this->grantTo($holder, $this->carrying(self::CARRIED))->id;

        $this->assertTakenInOrder(HoldingType::CertificationHolding, (string) $holder->public_id, $first, $second);
    }

    public function test_a_stamp_of_several_roles_given_takes_their_rows_in_order_of_row_key_whatever_order_it_is_given(): void
    {
        [$holder] = $this->signedIn();
        $this->give($holder, self::CARRIED);
        $this->give($holder, self::CARRIED);
        $grants = DB::table('role_grants')->where('person_id', $holder->id)->orderBy('id')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        $this->assertCount(2, $grants);

        $this->assertTakenInOrder(HoldingType::RoleGrant, (string) $holder->public_id, $grants[0], $grants[1]);
    }

    /**
     * Stamp two holdings of one type, both an hour or more old, given the later first, in a process of its own
     * while another connection holds the later one's row; and assert that the stamp holds the earlier row while
     * it waits at the later one, then stamps both once let go.
     *
     * @param  HoldingType  $type  The holdings' type.
     * @param  string  $personId  The holder's public id.
     * @param  int  $first  The earlier holding's row key.
     * @param  int  $second  The later holding's row key.
     */
    private function assertTakenInOrder(HoldingType $type, string $personId, int $first, int $second): void
    {
        $this->assertLessThan($second, $first);
        $long = now()->toImmutable()->subHours(2);
        $this->stampedAt($type, $first, $long);
        $this->stampedAt($type, $second, $long);
        [$table, $column] = self::tableOf($type);
        $other = $this->connection();
        $watcher = $this->connection();
        $other->beginTransaction();
        $other->prepare("SELECT {$column} FROM {$table} WHERE {$column} = ? FOR UPDATE")->execute([$second]);
        $process = null;
        $pipes = [];

        try {
            // Given the later holding first; it waits at the later one, which the other connection holds.
            $process = proc_open([PHP_BINARY, '-r', TestClock::carriedInto(ConcurrentStamp::command($type, $personId, [$second, $first]))], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $this->assertTrue($this->waitingForALock($watcher), 'The stamp did not come to wait.');
            $taken = null;
            try {
                $other->prepare("SELECT {$column} FROM {$table} WHERE {$column} = ? FOR UPDATE NOWAIT")->execute([$first]);
                $taken = false;
            } catch (\PDOException $exception) {
                $taken = $exception->getCode() === '55P03';
            }
            $this->assertTrue($taken, 'The stamp took the earlier holding before it came to the later one.');
        } finally {
            $other->rollBack();
            $done = is_resource($process) ? (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]) : '';
            if (is_resource($process)) {
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
            }
        }

        $this->assertSame('done', $done);
        $this->assertNotSame($long->utc()->format('Y-m-d H:i:s'), substr((string) $this->stampOf($type, $first), 0, 19));
        $this->assertNotSame($long->utc()->format('Y-m-d H:i:s'), substr((string) $this->stampOf($type, $second), 0, 19));
    }

    /**
     * The table of a type's stamps and its column of row keys.
     *
     * @param  HoldingType  $type  The holdings' type.
     * @return array{0: string, 1: string}
     */
    private static function tableOf(HoldingType $type): array
    {
        return match ($type) {
            HoldingType::RoleGrant => ['role_grant_uses', 'role_grant_id'],
            HoldingType::CertificationHolding => ['certification_holding_uses', 'certification_holding_id'],
        };
    }

    /**
     * The permission function as a new request has it: nothing remembered of what was stamped or held.
     */
    private function freshAnswers(): PermissionFunction
    {
        $this->app->forgetInstance(HoldingUses::class);
        $this->app->forgetInstance(PermissionFunction::class);

        return $this->answers();
    }

    /**
     * Stamp a holding as used at a moment, as an earlier call did.
     *
     * @param  HoldingType  $type  The holding's type.
     * @param  int  $key  The holding's row key.
     * @param  CarbonImmutable  $at  When.
     * @return string The stamp as the database keeps it.
     */
    private function stampedAt(HoldingType $type, int $key, CarbonImmutable $at): string
    {
        [$table, $column] = self::tableOf($type);
        $this->app->make(WorkingStore::class)->statement(
            $type === HoldingType::RoleGrant ? WorkingTable::RoleGrantUses : WorkingTable::CertificationHoldingUses,
            "INSERT INTO {$table} ({$column}, last_used_at) VALUES (?, ?::timestamptz) "
            ."ON CONFLICT ({$column}) DO UPDATE SET last_used_at = EXCLUDED.last_used_at",
            [$key, $at->utc()->format('Y-m-d H:i:s.uP')],
        );

        return (string) $this->stampOf($type, $key);
    }

    /**
     * A holding's stamp as the database keeps it.
     *
     * @param  HoldingType  $type  The holding's type.
     * @param  int  $key  The holding's row key.
     */
    private function stampOf(HoldingType $type, int $key): ?string
    {
        [$table, $column] = self::tableOf($type);
        $stamp = DB::table($table)->where($column, $key)->value('last_used_at');

        return is_string($stamp) ? $stamp : null;
    }

    /**
     * Whether a connection of the run's database comes to wait for a lock on a row, within half a minute.
     *
     * @param  \PDO  $watcher  A connection of the test's own.
     */
    private function waitingForALock(\PDO $watcher): bool
    {
        $waiting = $watcher->prepare("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock' AND wait_event <> 'advisory'");
        $deadline = microtime(true) + 30.0;
        do {
            $waiting->execute();
            if ((int) $waiting->fetchColumn() >= 1) {
                return true;
            }
        } while (microtime(true) < $deadline);

        return false;
    }

    /**
     * A connection of the test's own to the run's database.
     */
    private function connection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }
}
