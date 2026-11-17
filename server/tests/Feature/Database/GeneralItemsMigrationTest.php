<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Services\Audit\MigrationWindow;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Database\MigratesAnOlderSchema;
use Tests\TestCase;
use Tests\TestRun;

/**
 * The migration that makes an item general (database/migrations/2026_11_18_340101_add_what_makes_an_item_general.php,
 * docs/design.md D307, PAY-18), run on a database that holds an item, its price and a recurring item made
 * before it: a scratch database is made from every migration before it, the rows are written in the old
 * shape, and the migration and every one after it are run. The item is no donation and has no description,
 * the price keeps its amount, the recurring item has no amount of its own, no row is added or lost, and a
 * price may now have no amount, while a recurring item's own amount is above nothing.
 */
final class GeneralItemsMigrationTest extends TestCase
{
    use MigratesAnOlderSchema;

    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_18_340101_add_what_makes_an_item_general.php';

    public function test_the_rows_that_exist_read_back_with_the_new_facts_filled_and_nothing_lost(): void
    {
        $scratch = TestRun::current()->name.'g';
        $server = $this->lockedServerConnection($scratch);
        $connectionName = DB::getDefaultConnection();
        $setting = "database.connections.{$connectionName}.database";
        $original = config($setting);
        try {
            $server->exec('CREATE DATABASE "'.$scratch.'"');
            config([$setting => $scratch]);
            DB::purge($connectionName);

            $files = glob(database_path('migrations/*.php')) ?: [];
            sort($files);
            $this->migrateAnOlderSchema(array_values(array_filter($files, static fn (string $file): bool => strcmp(basename($file), self::MIGRATION) < 0)));
            $this->assertFalse(DB::getSchemaBuilder()->hasColumn('items', 'donation'), 'The scratch database holds the old shape.');
            $this->writeOldRows();

            $this->migrate(array_values(array_filter($files, static fn (string $file): bool => strcmp(basename($file), self::MIGRATION) >= 0)));

            $item = DB::table('items')->where('public_id', 'ItemOldShape0000000001')->first();
            $this->assertNotNull($item);
            $this->assertSame(['Storage tote', false, null], [$item->name, $item->donation, $item->description]);
            $this->assertSame(700, (int) DB::table('item_prices')->where('public_id', 'PriceOldShape000000001')->value('price_amount'));
            $this->assertNull(DB::table('recurring_items')->where('public_id', 'HoldingOldShape0000001')->value('amount'));
            foreach (['items', 'item_prices', 'recurring_items'] as $table) {
                $this->assertSame(1, DB::table($table)->count(), "One row in {$table}, as before.");
            }
            $this->assertNull(DB::scalar("SELECT column_default FROM information_schema.columns WHERE table_name = 'items' AND column_name = 'donation'"), 'The column keeps no default.');

            $window = $this->app->make(MigrationWindow::class);
            $window->during(static fn (): int => DB::update("UPDATE item_prices SET price_amount = NULL WHERE public_id = 'PriceOldShape000000001'"));
            $this->assertNull(DB::table('item_prices')->where('public_id', 'PriceOldShape000000001')->value('price_amount'), 'A price may have no amount.');
            try {
                $window->during(static fn (): int => DB::update("UPDATE recurring_items SET amount = 0 WHERE public_id = 'HoldingOldShape0000001'"));
                $this->fail('A recurring item\'s own amount of nothing was stored.');
            } catch (QueryException $refused) {
                $this->assertStringContainsString('recurring_items_amount_above_nothing', $refused->getMessage());
            }
        } finally {
            DB::disconnect($connectionName);
            config([$setting => $original]);
            DB::purge($connectionName);
            $server->exec('DROP DATABASE IF EXISTS "'.$scratch.'" WITH (FORCE)');
        }
    }

    /**
     * Write an item, its price and a recurring item of it, in the shape before the migration.
     */
    private function writeOldRows(): void
    {
        $this->app->make(MigrationWindow::class)->during(static function (): void {
            $now = now()->toDateTimeString();
            $today = now()->toDateString();
            $person = DB::table('people')->insertGetId(['public_id' => 'PersonOldShape00000001', 'name' => 'Sample Person', 'created_at' => $now, 'updated_at' => $now]);
            $item = DB::table('items')->insertGetId(['public_id' => 'ItemOldShape0000000001', 'name' => 'Storage tote', 'numbered' => false, 'taken_by' => 'membersInGoodStanding', 'grace_period_seconds' => 0, 'offered' => true, 'created_at' => $now, 'updated_at' => $now]);
            $price = DB::table('item_prices')->insertGetId(['public_id' => 'PriceOldShape000000001', 'item_id' => $item, 'term' => 'monthly', 'price_amount' => 700, 'price_currency' => 'USD', 'offered' => true, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('recurring_items')->insert([
                'public_id' => 'HoldingOldShape0000001', 'item_id' => $item, 'item_price_id' => $price, 'holder_person_id' => $person, 'payer_person_id' => $person,
                'billed_by' => 'here', 'counted_from' => $today, 'started_on' => $today, 'assigned_without_charge' => false, 'created_at' => $now, 'updated_at' => $now,
            ]);
        });
    }

    /**
     * Run some migrations on the default connection, as the mh db commands run them.
     *
     * @param  list<string>  $files  The migrations, by their full paths.
     */
    private function migrate(array $files): void
    {
        $console = $this->app->make(Kernel::class);
        $exitCode = $this->app->make(MigrationWindow::class)->during(static fn (): int => $console->call('migrate', ['--path' => $files, '--realpath' => true, '--force' => true]));
        $this->assertSame(0, $exitCode, $console->output());
    }

    /**
     * A connection to the database server itself, holding a lock on a scratch database's name for as long
     * as it is open, so no other run takes the name.
     *
     * @param  string  $name  The scratch database's name.
     */
    private function lockedServerConnection(string $name): \PDO
    {
        $connection = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname=postgres',
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $connection->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$name]);

        return $connection;
    }
}
