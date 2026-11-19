<?php

/*
 * The integration key that registered a person for an event (docs/design.md EVT-3, API-22): a key given
 * the permission to manage registrations registers people, and the registration records the key as who
 * registered it. `event_registrations.registered_by_person_id` may now be null, and the table gains
 * `registered_by_integration_key_id`, the key, null for a registration a person made. A check holds that
 * exactly one of the two is set. Every registration on file was made by a person and keeps that person.
 * No foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Let the person be null, add the key, and hold that exactly one is set.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE event_registrations ALTER COLUMN registered_by_person_id DROP NOT NULL');
        Schema::table('event_registrations', function (Blueprint $table): void {
            $table->foreignId('registered_by_integration_key_id')->nullable()->constrained('integration_keys');
            $table->index('registered_by_integration_key_id');
        });
        DB::statement('ALTER TABLE event_registrations ADD CONSTRAINT event_registrations_one_registrar CHECK ((registered_by_person_id IS NULL) <> (registered_by_integration_key_id IS NULL))');
    }
};
