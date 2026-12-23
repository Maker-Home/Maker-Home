<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front;

use App\Console\Front\MigrationTables;
use PHPUnit\Framework\TestCase;

/**
 * The tables each migration of the server changes, read from its schema calls and the SQL it writes out.
 */
final class MigrationTablesTest extends TestCase
{
    public function test_the_schema_calls_name_their_tables_and_a_rename_both(): void
    {
        $source = <<<'PHP'
            <?php
            return new class extends Migration
            {
                public function up(): void
                {
                    Schema::create('tool_loans', function (Blueprint $table): void {
                        $table->foreignId('person_id')->constrained('people');
                    });
                    Schema::table('areas', function (Blueprint $table): void {
                        $table->text('note')->nullable();
                    });
                    Schema::rename('old_names', 'new_names');
                    Schema::dropIfExists('leftovers');
                    if (Schema::hasTable('ignored')) {
                        return;
                    }
                }
            };
            PHP;

        $this->assertSame(['tool_loans', 'areas', 'old_names', 'new_names', 'leftovers'], MigrationTables::in($source), 'A foreign key\'s table and a table only asked about are not changed.');
    }

    public function test_the_sql_a_migration_writes_out_names_the_tables_it_changes(): void
    {
        $source = <<<'PHP'
            <?php
            return new class extends Migration
            {
                public function up(): void
                {
                    DB::statement('ALTER TABLE ONLY "memberships" ADD CONSTRAINT memberships_ends CHECK (ends_on > starts_on)');
                    DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS badges_once ON badges (person_id)');
                    DB::update('UPDATE settings SET value = ? WHERE name = ?', ['true', 'a']);
                    DB::unprepared(<<<'SQL'
                        INSERT INTO roles (name) VALUES ('desk');
                        DELETE FROM role_permissions WHERE role_id IS NULL;
                        INSERT INTO kept (id) VALUES (1) ON CONFLICT (id) DO UPDATE SET id = 1;
                        SQL);
                    DB::table('idempotency_keys')->whereIn('operation_id', ['a'])->delete();
                }
            };
            PHP;

        $this->assertSame(['memberships', 'badges', 'settings', 'roles', 'role_permissions', 'kept', 'idempotency_keys'], MigrationTables::in($source));
    }

    public function test_a_name_held_in_a_constant_a_variable_or_a_loop_is_read_and_one_worked_out_otherwise_is_not(): void
    {
        $source = <<<'PHP'
            <?php
            return new class extends Migration
            {
                private const string TABLE = 'personal_tokens';

                private const array TABLES = ['course_documents' => ['course_id', 'courses'], 'certification_documents' => ['certification_id', 'certifications']];

                public function up(): void
                {
                    Schema::table(self::TABLE, function (Blueprint $table): void {});
                    $earnings = 'instructor_earnings';
                    Schema::create($earnings, function (Blueprint $table): void {});
                    foreach (self::TABLES as $name => [$column, $records]) {
                        DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_once UNIQUE ({$column}, document_id)");
                    }
                    foreach (['events', 'courses'] as $table) {
                        DB::statement("ALTER TABLE {$table} ADD COLUMN note text");
                    }
                    DB::statement('ALTER TABLE '.$this->tableName().' ADD COLUMN note text');
                }
            };
            PHP;

        $this->assertSame(['personal_tokens', 'instructor_earnings', 'course_documents', 'certification_documents', 'events', 'courses'], MigrationTables::in($source), 'A name a method works out is not read.');
        $this->assertSame([], MigrationTables::in("<?php\nreturn new class extends Migration { public function up(): void { app(StartingRoleSeeder::class)->seed(); } };"), 'A service\'s tables are not read.');
    }

    public function test_every_migration_of_the_server_that_changes_a_table_itself_names_one(): void
    {
        $files = glob(dirname(__DIR__, 4).'/database/migrations/*.php') ?: [];
        $this->assertNotEmpty($files);
        $unread = [];
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            $changesItself = preg_match('/Schema::(?:create|table|rename|drop|dropIfExists)\(|DB::(?:table|statement|unprepared|update|insert|delete|affectingStatement)\(/', $source) === 1;
            if ($changesItself && MigrationTables::in($source) === []) {
                $unread[] = basename($file);
            }
        }

        $this->assertSame([], $unread, 'A migration that changes a table through the schema builder or its own SQL is read; only one that works through a service says its tables are not read.');
    }
}
