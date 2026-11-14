<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\HasDeferredSteps;
use App\Enums\RateLimits\SecurityEventKind;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyUnusualUses;
use App\Services\RateLimits\SecurityEvents;
use App\Support\PublicIdGenerator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The index on the key each security event is about (docs/design.md SEC-28, OPS-11): its deferred step,
 * which a test run's database is migrated without, is run here twice, as `mh db redefer` may run it, and
 * leaves one valid index; and a key's newest events are read through it, so a key counted from many
 * addresses is read by its newest rows and not by all of them.
 */
final class KeyEventIndexTest extends TestCase
{
    private const string MIGRATION = '2026_11_13_120100_index_the_key_of_each_security_event.php';

    private const string INDEX = 'security_events_subject_key_index';

    public function test_the_step_run_twice_leaves_one_valid_index_and_a_keys_newest_events_are_read_through_it(): void
    {
        $steps = require database_path('migrations/'.self::MIGRATION);
        $this->assertInstanceOf(HasDeferredSteps::class, $steps);
        $window = $this->app->make(MigrationWindow::class);

        // As the runner of deferred steps runs a step: inside its migration's window.
        for ($run = 1; $run <= 2; $run++) {
            foreach ($steps->deferredSteps() as $step) {
                $window->during(static fn (): int => $step->perform(DB::connection()));
            }
        }

        $found = DB::select(
            'SELECT pg_index.indisvalid AS valid FROM pg_index JOIN pg_class ON pg_class.oid = pg_index.indexrelid
            WHERE pg_class.relname = ? AND pg_class.relnamespace = current_schema()::regnamespace',
            [self::INDEX],
        );
        $this->assertCount(1, $found);
        $this->assertTrue((bool) $found[0]->valid);

        $ids = $this->app->make(PublicIdGenerator::class);
        $flooded = $ids->next()->value;
        $other = $ids->next()->value;
        $events = $this->app->make(SecurityEvents::class);
        for ($i = 0; $i < 3000; $i++) {
            $events->countRefusal(SecurityEventKind::KeyNewAddress, $flooded.' 2001:db8:'.dechex($i).'::');
        }
        $events->countRefusal(SecurityEventKind::KeyNewAddress, $other.' 192.0.2.9');
        $window->during(static fn (): bool => DB::statement('ANALYZE security_events'));
        $statements = [];
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            $statements[] = [$query->sql, $query->bindings];
        });

        $read = $events->aboutKeys([SecurityEventKind::KeyNewAddress, SecurityEventKind::KeyUnusualVolume], [$flooded, $other], KeyUnusualUses::MOST);

        $this->assertCount(KeyUnusualUses::MOST + 1, $read);
        $this->assertCount(1, $statements);
        [$sql, $bindings] = $statements[0];
        $plan = implode("\n", array_map(static fn (\stdClass $line): string => (string) ($line->{'QUERY PLAN'} ?? ''), DB::select('EXPLAIN '.$sql, $bindings)));
        $this->assertStringContainsString(self::INDEX, $plan, "The statement reads through the index:\n{$plan}");
        $this->assertStringContainsString('Limit', $plan, "Each key's read stops at its most:\n{$plan}");
    }
}
