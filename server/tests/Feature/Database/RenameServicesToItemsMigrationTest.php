<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\MigrationWindow;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Database\MigratesAnOlderSchema;
use Tests\TestCase;
use Tests\TestRun;

/**
 * The migration that renames a service to an item (database/migrations/2026_11_18_090101_rename_services_to_items.php,
 * docs/design.md D307), run on a database that holds services: a scratch database is made from every
 * migration before it, on the code of today, and holds a service with its terms and units, a holding
 * with a paid span, an announcement and a unit found empty, a waitlist entry, an invoice line of the
 * holding's term, a recovery case, the tax table's row and a discount code for that type of line, a
 * permission set apart, two settings, a saved wording, a hook not yet sent and a subscription to it, a
 * queue's taken item, a saved view of a report and a scheduled job, each in the old shape. The migration
 * is run, then every one after it, and each row is read back under the new names, with nothing added or
 * lost. The chain still holds, the catalog names a service nowhere, and every table the migration touches
 * is as a fresh install builds it, which is the run's own database.
 *
 * The old-shaped rows are written with plain statements, inside the window the migrator opens, because no
 * code writes the old shape any more. A second case shows the migration refusing while a job waits.
 */
final class RenameServicesToItemsMigrationTest extends TestCase
{
    use MigratesAnOlderSchema;

    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_18_090101_rename_services_to_items.php';

    /** @var list<string> The tables, by their new names, whose name or columns the migration renames. */
    private const array TOUCHED = ['items', 'item_prices', 'item_units', 'recurring_items', 'recurring_item_periods', 'item_announcements', 'item_waitlist_entries', 'unit_releases'];

    public function test_a_database_holding_services_reads_back_under_the_new_names(): void
    {
        $fresh = $this->catalog();
        $scratch = TestRun::current()->name.'s';
        $server = $this->lockedServerConnection($scratch);
        $connectionName = DB::getDefaultConnection();
        $setting = "database.connections.{$connectionName}.database";
        $original = config($setting);
        try {
            $server->exec('CREATE DATABASE "'.$scratch.'"');
            config([$setting => $scratch]);
            DB::purge($connectionName);

            $files = $this->migrationFiles();
            $this->migrateAnOlderSchema(array_values(array_filter($files, static fn (string $file): bool => strcmp(basename($file), self::MIGRATION) < 0)));
            $this->assertTrue(DB::getSchemaBuilder()->hasTable('services'), 'The scratch database holds the old names.');
            $this->writeOldRows();
            $entries = DB::select('SELECT id, record_type, changes::text AS changes FROM audit_entries ORDER BY id');

            $this->migrate([database_path('migrations/'.self::MIGRATION)]);
            $later = array_values(array_filter($files, static fn (string $file): bool => strcmp(basename($file), self::MIGRATION) > 0));
            if ($later !== []) {
                $this->migrate($later);
            }

            $item = $this->row('items', 'ItemOldShape0000000001');
            $this->assertSame('Storage tote', $item->name);
            $price = $this->row('item_prices', 'PriceOldShape000000001');
            $this->assertSame([$item->id, 'monthly', 700], [$price->item_id, $price->term, (int) $price->price_amount]);
            $unit = $this->row('item_units', 'UnitOldShape0000000001');
            $this->assertSame([$item->id, 'T-12'], [$unit->item_id, $unit->number]);
            $recurring = $this->row('recurring_items', 'HoldingOldShape0000001');
            $this->assertSame([$item->id, $price->id, $unit->id], [$recurring->item_id, $recurring->item_price_id, $recurring->item_unit_id]);
            $this->assertSame($recurring->id, DB::table('recurring_item_periods')->where('public_id', 'PeriodOldShape00000001')->value('recurring_item_id'));
            $this->assertSame($recurring->id, DB::table('item_announcements')->value('recurring_item_id'));
            $this->assertSame([$unit->id, $recurring->id], array_values((array) DB::table('unit_releases')->where('public_id', 'ReleaseOldShape0000001')->first(['item_unit_id', 'recurring_item_id'])));
            $this->assertSame($item->id, DB::table('item_waitlist_entries')->where('public_id', 'EntryOldShape000000001')->value('item_id'));
            foreach (['items', 'item_prices', 'item_units', 'recurring_items', 'recurring_item_periods', 'item_announcements', 'item_waitlist_entries', 'unit_releases'] as $table) {
                $this->assertSame(1, DB::table($table)->count(), "One row in {$table}, as before.");
            }

            $this->assertSame(['itemTerm', 700], [DB::table('invoice_lines')->where('public_id', 'LineOldShape0000000001')->value('type'), (int) DB::table('invoice_lines')->where('public_id', 'LineOldShape0000000001')->value('amount')]);
            $this->assertSame('membershipTerm', DB::table('invoice_lines')->where('public_id', 'LineOldShape0000000002')->value('type'), 'Another type of line is left.');
            $this->assertSame('itemTerm', DB::table('recovery_cases')->where('public_id', 'CaseOldShape0000000001')->value('type'));
            $this->assertSame('itemTerm', DB::table('line_type_tax_classes')->where('public_id', 'TaxOldShape00000000001')->value('line_type'));
            $this->assertSame('itemTerm', DB::table('discount_codes')->where('public_id', 'CodeOldShape0000000001')->value('line_type'));
            $this->assertSame(['members.recurringItem.take', 'money.item.manage'], DB::table('role_permissions_apart')->whereIn('public_id', ['ApartOldShape000000001', 'ApartOldShape000000002'])->orderBy('permission')->pluck('permission')->all());
            $this->assertSame(['itemExpiringNoticeDays', 'itemWaitlistOfferSeconds'], DB::table('settings')->whereIn('public_id', ['SettingOldShape0000001', 'SettingOldShape0000002'])->orderBy('name')->pluck('name')->all());
            $wording = $this->row('notification_wordings', 'WordingOldShape0000001');
            $this->assertSame(['item.taken', 'You now have {service}.'], [$wording->notification_key, $wording->body], 'The key is renamed; the words an admin wrote are not.');
            $this->assertSame('recovery.item', DB::table('notification_wordings')->where('public_id', 'WordingOldShape0000002')->value('notification_key'));
            $hook = $this->row('hook_outbox', 'HookOldShape0000000001');
            $this->assertSame('recurringItem.started', $hook->name);
            $this->assertEquals(['recurringItemId' => 'HoldingOldShape0000001', 'itemId' => 'ItemOldShape0000000001', 'personId' => 'PersonOldShape00000001'], json_decode((string) $hook->ids, true));
            $this->assertSame(['person.changed', 'recurringItem.expired', 'item.waitlistOffered'], json_decode((string) DB::table('webhook_subscriptions')->where('public_id', 'SubscriptionOldShape01')->value('hooks'), true));
            $this->assertSame(['expiredItems', 'recurringItem'], array_values((array) DB::table('queue_item_takes')->where('public_id', 'TakeOldShape0000000001')->first(['queue_key', 'record_type'])));
            $this->assertSame(['recurringItemsByState', 'item'], array_values((array) DB::table('saved_views')->where('public_id', 'ViewOldShape0000000001')->first(['report_key', 'group_by'])));
            $this->assertSame('items.offerItemUnits', DB::table('scheduled_jobs')->where('public_id', 'JobOldShape00000000001')->value('job'));
            $this->assertSame('O', DB::scalar("SELECT tgenabled FROM pg_trigger WHERE tgname = 'ledger_invoice_lines_only_added'"), 'The ledger\'s guard stands again.');
            try {
                $this->app->make(MigrationWindow::class)->during(static fn (): int => DB::update("UPDATE invoice_lines SET type = 'serviceTerm' WHERE public_id = 'LineOldShape0000000001'"));
                $this->fail('A line of the ledger was changed after the migration.');
            } catch (QueryException $refused) {
                $this->assertStringContainsString('only ever added to', $refused->getMessage());
            }

            $this->assertEquals($entries, DB::select('SELECT id, record_type, changes::text AS changes FROM audit_entries WHERE id <= ? ORDER BY id', [(int) end($entries)->id]), 'The entries written before keep the names they were written with.');
            $this->assertSame([], $this->namesSayingService(), 'The catalog names a service nowhere.');
            $verdict = $this->app->make(AuditChainVerifier::class)->verify();
            $this->assertNull($verdict->brokenAt, (string) $verdict->reason);
            $upgraded = $this->catalog();
            $touched = array_flip(self::TOUCHED);
            $this->assertEquals(array_intersect_key($fresh, $touched), array_intersect_key($upgraded, $touched), 'The upgraded schema is the one a fresh install builds.');
        } finally {
            DB::disconnect($connectionName);
            config([$setting => $original]);
            DB::purge($connectionName);
            $server->exec('DROP DATABASE IF EXISTS "'.$scratch.'" WITH (FORCE)');
        }
    }

    public function test_it_refuses_while_a_job_waits_and_changes_nothing(): void
    {
        $window = $this->app->make(MigrationWindow::class);
        DB::beginTransaction();
        try {
            $waiting = (int) DB::scalar('SELECT count(*) FROM jobs') + 1;
            $window->during(static function (): void {
                DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{"displayName":"Work"}', 'attempts' => 0, 'available_at' => 0, 'created_at' => 0]);
            });
            try {
                $window->during(static function (): void {
                    (require database_path('migrations/'.self::MIGRATION))->up();
                });
                $this->fail('The migration ran with a job waiting.');
            } catch (\RuntimeException $refused) {
                $this->assertStringContainsString("holds {$waiting} job(s)", $refused->getMessage());
            }
            $this->assertTrue(DB::getSchemaBuilder()->hasTable('items'));
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Write one row of each table and stored name the migration renames or rewrites, in the old shape.
     */
    private function writeOldRows(): void
    {
        $this->app->make(MigrationWindow::class)->during(static function (): void {
            $now = now()->toDateTimeString();
            $today = now()->toDateString();
            $person = DB::table('people')->insertGetId(['public_id' => 'PersonOldShape00000001', 'name' => 'Sample Person', 'created_at' => $now, 'updated_at' => $now]);
            $service = DB::table('services')->insertGetId(['public_id' => 'ItemOldShape0000000001', 'name' => 'Storage tote', 'numbered' => true, 'taken_by' => 'membersInGoodStanding', 'grace_period_seconds' => 0, 'offered' => true, 'created_at' => $now, 'updated_at' => $now]);
            $term = DB::table('service_terms')->insertGetId(['public_id' => 'PriceOldShape000000001', 'service_id' => $service, 'term' => 'monthly', 'price_amount' => 700, 'price_currency' => 'USD', 'offered' => true, 'created_at' => $now, 'updated_at' => $now]);
            $unit = DB::table('service_units')->insertGetId(['public_id' => 'UnitOldShape0000000001', 'service_id' => $service, 'number' => 'T-12', 'location' => 'The tote rack', 'created_at' => $now, 'updated_at' => $now]);
            $holding = DB::table('service_holdings')->insertGetId([
                'public_id' => 'HoldingOldShape0000001', 'service_id' => $service, 'service_term_id' => $term, 'service_unit_id' => $unit, 'holder_person_id' => $person,
                'payer_person_id' => $person, 'billed_by' => 'here', 'counted_from' => $today, 'started_on' => $today, 'assigned_without_charge' => false, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $invoice = DB::table('invoices')->insertGetId(['public_id' => 'InvoiceOldShape0000001', 'payer_person_id' => $person, 'type' => 'planChange', 'currency' => 'USD', 'raised_at' => $now, 'due_on' => $today, 'blocks_registrations' => false, 'brought_by_import' => false, 'created_at' => $now, 'updated_at' => $now]);
            $line = DB::table('invoice_lines')->insertGetId(['public_id' => 'LineOldShape0000000001', 'invoice_id' => $invoice, 'position' => 1, 'type' => 'serviceTerm', 'for_record' => 'HoldingOldShape0000001', 'words' => 'Storage tote, by the month', 'amount' => 700, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('invoice_lines')->insert(['public_id' => 'LineOldShape0000000002', 'invoice_id' => $invoice, 'position' => 2, 'type' => 'membershipTerm', 'for_record' => 'MembershipOldShape0001', 'words' => 'Dues', 'amount' => 2500, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('service_holding_periods')->insert(['public_id' => 'PeriodOldShape00000001', 'service_holding_id' => $holding, 'starts_on' => $today, 'ends_on' => $today, 'invoice_line_id' => $line, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('service_announcements')->insert(['service_holding_id' => $holding, 'moment' => 'expiring', 'announced_at' => $now]);
            DB::table('unit_releases')->insert(['public_id' => 'ReleaseOldShape0000001', 'service_unit_id' => $unit, 'service_holding_id' => $holding, 'confirmed_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('service_waitlist_entries')->insert(['public_id' => 'EntryOldShape000000001', 'service_id' => $service, 'person_id' => $person, 'offers_missed' => 0, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('recovery_cases')->insert(['public_id' => 'CaseOldShape0000000001', 'payer_person_id' => $person, 'type' => 'serviceTerm', 'for_record' => 'HoldingOldShape0000001', 'cause' => 'noSavedMethod', 'opened_at' => $now, 'opened_on' => $today, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('line_type_tax_classes')->insert(['public_id' => 'TaxOldShape00000000001', 'line_type' => 'serviceTerm', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('discount_codes')->insert(['public_id' => 'CodeOldShape0000000001', 'code' => 'TOTE10', 'words' => 'Ten off a tote', 'starts_on' => $today, 'line_type' => 'serviceTerm', 'share_off_millionths' => 100000, 'created_at' => $now, 'updated_at' => $now]);
            $role = (int) DB::table('roles')->orderBy('id')->value('id');
            foreach ([['ApartOldShape000000001', 'members.serviceHolding.take'], ['ApartOldShape000000002', 'money.service.manage']] as [$id, $permission]) {
                DB::table('role_permissions_apart')->insert(['public_id' => $id, 'role_id' => $role, 'permission' => $permission, 'created_at' => $now, 'updated_at' => $now]);
            }
            foreach ([['SettingOldShape0000001', 'serviceExpiringNoticeDays', '10'], ['SettingOldShape0000002', 'serviceWaitlistOfferSeconds', '3600']] as [$id, $name, $value]) {
                DB::table('settings')->insert(['public_id' => $id, 'name' => $name, 'value' => $value, 'created_at' => $now, 'updated_at' => $now]);
            }
            DB::table('notification_wordings')->insert(['public_id' => 'WordingOldShape0000001', 'notification_key' => 'service.taken', 'body' => 'You now have {service}.', 'version' => 'short', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('notification_wordings')->insert(['public_id' => 'WordingOldShape0000002', 'notification_key' => 'recovery.service', 'body' => 'Your card was declined.', 'version' => 'short', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('hook_outbox')->insert(['public_id' => 'HookOldShape0000000001', 'name' => 'service.started', 'version' => 1, 'happened_at' => $now, 'created_at' => $now, 'changed_fields' => '[]', 'facts' => '{}',
                'ids' => '{"serviceHoldingId": "HoldingOldShape0000001", "serviceId": "ItemOldShape0000000001", "personId": "PersonOldShape00000001"}']);
            DB::table('webhook_subscriptions')->insert(['public_id' => 'SubscriptionOldShape01', 'address' => 'https://hooks.example.test/in', 'hooks' => '["person.changed", "service.expired", "service.waitlistOffered"]', 'carries_personal_data' => false, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('queue_item_takes')->insert(['public_id' => 'TakeOldShape0000000001', 'queue_key' => 'expiredServices', 'record_type' => 'serviceHolding', 'record_reference' => 'HoldingOldShape0000001', 'person_id' => $person, 'taken_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('saved_views')->insert(['public_id' => 'ViewOldShape0000000001', 'person_id' => $person, 'report_key' => 'serviceHoldingsByState', 'name' => 'Totes', 'parameters' => '{}', 'group_by' => 'service', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('scheduled_jobs')->insert(['public_id' => 'JobOldShape00000000001', 'job' => 'services.offerServiceUnits', 'schedule' => 'every minute', 'parameters' => '{}', 'created_at' => $now, 'updated_at' => $now]);
        });
    }

    /**
     * One row, by its public id, which must be there.
     *
     * @param  string  $table  The table.
     * @param  string  $publicId  The row's public id.
     */
    private function row(string $table, string $publicId): \stdClass
    {
        $row = DB::table($table)->where('public_id', $publicId)->first();
        $this->assertInstanceOf(\stdClass::class, $row, "{$publicId} is in {$table}.");

        return $row;
    }

    /**
     * The names of the catalog that say service, the marks of a tool or area out of service aside.
     *
     * @return list<string>
     */
    private function namesSayingService(): array
    {
        return array_values(array_filter(array_map(static fn (\stdClass $row): string => (string) $row->name, DB::select(<<<'SQL'
            SELECT c.relname AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relname ILIKE '%service%'
            UNION ALL SELECT conname FROM pg_constraint WHERE connamespace = 'public'::regnamespace AND conname ILIKE '%service%'
            UNION ALL SELECT table_name || '.' || column_name FROM information_schema.columns WHERE table_schema = 'public' AND column_name ILIKE '%service%'
            SQL)), static fn (string $name): bool => ! str_contains($name, 'out_of_service')));
    }

    /**
     * The schema of the database the default connection is on, by table: its columns, its constraints,
     * its indexes and the sequences it owns, by name, in a fixed order.
     *
     * @return array<string, list<string>>
     */
    private function catalog(): array
    {
        $catalog = [];
        foreach (DB::select(<<<'SQL'
            SELECT table_name AS owner, 'column ' || column_name || ' ' || data_type || ' ' || is_nullable || ' ' || coalesce(column_default, '') AS line
                FROM information_schema.columns WHERE table_schema = 'public'
            UNION ALL SELECT conrelid::regclass::text, 'constraint ' || conname || ' ' || pg_get_constraintdef(oid)
                FROM pg_constraint WHERE connamespace = 'public'::regnamespace AND conrelid <> 0
            UNION ALL SELECT tablename, 'index ' || indexdef FROM pg_indexes WHERE schemaname = 'public'
            UNION ALL SELECT d.refobjid::regclass::text, 'sequence ' || c.relname
                FROM pg_class c JOIN pg_depend d ON d.objid = c.oid AND d.deptype = 'a' AND d.refclassid = 'pg_class'::regclass
                WHERE c.relkind = 'S' AND c.relnamespace = 'public'::regnamespace
            ORDER BY 1, 2
            SQL) as $row) {
            $catalog[(string) $row->owner][] = (string) $row->line;
        }

        return $catalog;
    }

    /**
     * Every migration file of the application, in the order they apply.
     *
     * @return list<string>
     */
    private function migrationFiles(): array
    {
        $files = glob(database_path('migrations/*.php')) ?: [];
        sort($files);

        return $files;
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
