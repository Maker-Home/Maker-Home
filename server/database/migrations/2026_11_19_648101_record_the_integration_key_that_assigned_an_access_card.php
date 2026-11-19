<?php

/*
 * The integration key that assigned an access card (docs/design.md ACC-6, API-22): a key given the
 * permission to assign cards assigns one, and the card records the key. The table gains
 * `assigned_by_integration_key_id` beside `assigned_by_person_id`, which stays nullable since a card may
 * be assigned with nobody calling, so at most one of the two is set. Every row on file keeps its person
 * and names no key. No foreign key acts (R51). Safe to run again.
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
        if (! Schema::hasColumn('access_cards', 'assigned_by_integration_key_id')) {
            Schema::table('access_cards', function (Blueprint $table): void {
                $table->foreignId('assigned_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('assigned_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE access_cards DROP CONSTRAINT IF EXISTS access_cards_one_assigned_by');
        DB::statement('ALTER TABLE access_cards ADD CONSTRAINT access_cards_one_assigned_by CHECK (assigned_by_person_id IS NULL OR assigned_by_integration_key_id IS NULL)');
    }
};
