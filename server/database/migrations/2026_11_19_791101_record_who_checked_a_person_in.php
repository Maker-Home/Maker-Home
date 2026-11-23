<?php

/*
 * Who checked a person in (docs/design.md EVT-9, EVT-34, API-22): a check-in records the person who made it,
 * or the integration key where a key called alone, so that a check-in an instructor of the class made can let
 * the person onto a tool that waits for one. A row made before this names neither, so at most one of the two
 * is set. No foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the person's column and the key's, each with its index, and hold that at most one is set.
     */
    public function up(): void
    {
        Schema::table('event_check_ins', function (Blueprint $table): void {
            $table->foreignId('checked_in_by_person_id')->nullable()->constrained('people');
            $table->foreignId('checked_in_by_integration_key_id')->nullable()->constrained('integration_keys');
            $table->index('checked_in_by_person_id');
            $table->index('checked_in_by_integration_key_id');
        });
        DB::statement('ALTER TABLE event_check_ins ADD CONSTRAINT event_check_ins_one_checked_in_by CHECK (checked_in_by_person_id IS NULL OR checked_in_by_integration_key_id IS NULL)');
    }
};
