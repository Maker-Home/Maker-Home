<?php

/*
 * The integration key that declared or lifted a closure (docs/design.md EVT-27, API-22): a key given the
 * permission to declare closures declares and lifts one, and the closure records the key.
 * `declared_by_person_id` may now be null, and the table gains `declared_by_integration_key_id` and
 * `lifted_by_integration_key_id`. A closure is always declared by someone, so exactly one of its declarers
 * is set; at most one of its lifters is. `closures_lifted_whole` is made again: a closure lifted names
 * exactly one who lifted it, with its announcement, and one not lifted names neither. Every row on file
 * keeps its person and names no key. No foreign key acts (R51). Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the key's column beside the person's, and hold that they fit together.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE closures ALTER COLUMN declared_by_person_id DROP NOT NULL');
        if (! Schema::hasColumn('closures', 'declared_by_integration_key_id')) {
            Schema::table('closures', function (Blueprint $table): void {
                $table->foreignId('declared_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('declared_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE closures DROP CONSTRAINT IF EXISTS closures_one_declared_by');
        DB::statement('ALTER TABLE closures ADD CONSTRAINT closures_one_declared_by CHECK ((declared_by_person_id IS NULL) <> (declared_by_integration_key_id IS NULL))');
        if (! Schema::hasColumn('closures', 'lifted_by_integration_key_id')) {
            Schema::table('closures', function (Blueprint $table): void {
                $table->foreignId('lifted_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('lifted_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE closures DROP CONSTRAINT IF EXISTS closures_one_lifted_by');
        DB::statement('ALTER TABLE closures ADD CONSTRAINT closures_one_lifted_by CHECK (lifted_by_person_id IS NULL OR lifted_by_integration_key_id IS NULL)');
        DB::statement('ALTER TABLE closures DROP CONSTRAINT IF EXISTS closures_lifted_whole');
        DB::statement('ALTER TABLE closures ADD CONSTRAINT closures_lifted_whole CHECK ((lifted_at IS NULL) = (lifted_by_person_id IS NULL AND lifted_by_integration_key_id IS NULL) AND (lifted_at IS NULL) = (reopening_announcement IS NULL))');
    }
};
