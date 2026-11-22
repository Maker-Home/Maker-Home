<?php

/*
 * The access record keeps a door kept unlocked by itself for an event (docs/design.md EVT-39, ACC-13):
 * an entry of the action `unlock`, written once for each reader and span by the read of the reader's own
 * state, names the event (`event_id`) and the moment the door stops being kept unlocked
 * (`unlocked_until`), and no person. Both are set exactly on an unlock entry, an allowed unlock entry is
 * let name nobody, and one key writes one entry for each area, event and moment its door is kept
 * unlocked until.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the action, the two columns, their checks and the one entry for each key, area, event and moment.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE access_records DROP CONSTRAINT access_records_action');
        DB::statement("ALTER TABLE access_records ADD CONSTRAINT access_records_action CHECK (action IN ('start', 'ask', 'unlock'))");
        DB::statement('ALTER TABLE access_records ADD COLUMN event_id bigint NULL');
        DB::statement('ALTER TABLE access_records ADD CONSTRAINT access_records_event_id_foreign FOREIGN KEY (event_id) REFERENCES events (id)');
        DB::statement('ALTER TABLE access_records ADD COLUMN unlocked_until timestamp(6) with time zone NULL');
        DB::statement("ALTER TABLE access_records ADD CONSTRAINT access_records_unlock_names_its_event_and_end CHECK ((event_id IS NOT NULL) = (action = 'unlock') AND (unlocked_until IS NOT NULL) = (action = 'unlock'))");
        DB::statement('ALTER TABLE access_records DROP CONSTRAINT access_records_allowed_names_a_person');
        DB::statement("ALTER TABLE access_records ADD CONSTRAINT access_records_allowed_names_a_person CHECK (NOT allowed OR action = 'unlock' OR (person_id IS NOT NULL AND (credential_type IS NOT NULL OR action = 'ask')))");
        DB::statement("CREATE UNIQUE INDEX access_records_one_unlock_entry ON access_records (integration_key_id, area_id, event_id, unlocked_until) WHERE action = 'unlock'");
        DB::statement('CREATE INDEX access_records_event_id_index ON access_records (event_id) WHERE event_id IS NOT NULL');
    }
};
