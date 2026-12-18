<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use App\Services\Audit\MigrationWindow;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Makes the tables of the audit tests' own records in the run's database, once. They are record
 * tables: on no list, so the write guard treats them as it treats every record table.
 */
final class AuditTestTables
{
    /**
     * Make the tables unless the run has them already, as a migration's work, since the write guard lets
     * a schema statement through nowhere else.
     */
    public static function ensure(): void
    {
        app(MigrationWindow::class)->during(self::make(...));
    }

    /**
     * Make each table the run does not have yet.
     */
    private static function make(): void
    {
        if (! Schema::hasTable('audit_test_things')) {
            Schema::create('audit_test_things', function (Blueprint $table): void {
                $table->id();
                $table->text('public_id')->unique();
                $table->text('name');
                $table->text('contact_email')->nullable();
                $table->text('secret_hash')->nullable();
                $table->text('looked_up_at')->nullable();
                $table->timestampsTz(6);
            });
        }
        if (! Schema::hasTable('audit_test_links')) {
            Schema::create('audit_test_links', function (Blueprint $table): void {
                $table->id();
                $table->text('public_id')->unique();
                $table->text('label');
                $table->foreignId('audited_thing_id')->nullable()->constrained('audit_test_things');
                $table->foreignId('job_id')->nullable()->constrained('jobs');
                $table->timestampsTz(6);
            });
        }
        if (! Schema::hasTable('audit_test_notes')) {
            Schema::create('audit_test_notes', function (Blueprint $table): void {
                $table->id();
                $table->text('public_id')->unique();
                $table->foreignId('audited_thing_id')->constrained('audit_test_things');
                $table->text('text');
                $table->timestampsTz(6);
            });
        }
        if (! Schema::hasTable('audit_test_undeclared')) {
            Schema::create('audit_test_undeclared', function (Blueprint $table): void {
                $table->id();
                $table->text('public_id')->unique();
                $table->text('name');
                $table->text('nickname')->nullable();
                $table->timestampsTz(6);
            });
        }
    }
}
