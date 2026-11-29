<?php

/*
 * A piece of hardware is told of a change by a hook, and an admin unlocks it by hand (docs/design.md HW-7,
 * HW-16, EVT-39, INT-8, ACC-13).
 *
 * A hardware's subscription is a row of webhook_subscriptions that names its piece (`hardware_id`), one
 * that holds for each piece at most, with no address until the piece reports a port. An admin's unlock is
 * four columns of the piece: when it ends, when it was made, and by whom, a person or a key. A tool an
 * event or a course keeps unlocked has its time, as an area has. The access record's unlock entry may name
 * an admin's unlock in place of an event, and a tool in place of an area, and one key writes one entry
 * for each place, event or admin and end.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the columns, their checks and their indexes.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE webhook_subscriptions ADD COLUMN hardware_id bigint NULL');
        DB::statement('ALTER TABLE webhook_subscriptions ADD CONSTRAINT webhook_subscriptions_hardware_id_foreign FOREIGN KEY (hardware_id) REFERENCES hardware (id)');
        DB::statement('ALTER TABLE webhook_subscriptions ALTER COLUMN address DROP NOT NULL');
        DB::statement('ALTER TABLE webhook_subscriptions ADD CONSTRAINT webhook_subscriptions_address_or_hardware CHECK (address IS NOT NULL OR hardware_id IS NOT NULL)');
        DB::statement('CREATE UNIQUE INDEX webhook_subscriptions_one_of_each_hardware ON webhook_subscriptions (hardware_id) WHERE hardware_id IS NOT NULL AND removed_at IS NULL');

        DB::statement('ALTER TABLE hardware ADD COLUMN unlock_ends_at timestamp(6) with time zone NULL');
        DB::statement('ALTER TABLE hardware ADD COLUMN unlock_started_at timestamp(6) with time zone NULL');
        DB::statement('ALTER TABLE hardware ADD COLUMN unlock_started_by_person_id bigint NULL');
        DB::statement('ALTER TABLE hardware ADD CONSTRAINT hardware_unlock_started_by_person_id_foreign FOREIGN KEY (unlock_started_by_person_id) REFERENCES people (id)');
        DB::statement('ALTER TABLE hardware ADD COLUMN unlock_started_by_integration_key_id bigint NULL');
        DB::statement('ALTER TABLE hardware ADD CONSTRAINT hardware_unlock_started_by_integration_key_id_foreign FOREIGN KEY (unlock_started_by_integration_key_id) REFERENCES integration_keys (id)');
        DB::statement('ALTER TABLE hardware ADD CONSTRAINT hardware_unlock_whole CHECK ((unlock_ends_at IS NULL) = (unlock_started_at IS NULL) AND (unlock_ends_at IS NOT NULL OR (unlock_started_by_person_id IS NULL AND unlock_started_by_integration_key_id IS NULL)))');

        foreach (['event_access_tools', 'course_access_tools'] as $table) {
            DB::statement("ALTER TABLE {$table} ADD COLUMN unlock_seconds integer NULL");
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_unlock_seconds_at_least_a_minute CHECK (unlock_seconds IS NULL OR unlock_seconds >= 60)");
        }

        DB::statement('ALTER TABLE access_records ADD COLUMN unlocked_by_person_id bigint NULL');
        DB::statement('ALTER TABLE access_records ADD CONSTRAINT access_records_unlocked_by_person_id_foreign FOREIGN KEY (unlocked_by_person_id) REFERENCES people (id)');
        DB::statement('ALTER TABLE access_records ADD COLUMN unlocked_by_integration_key_id bigint NULL');
        DB::statement('ALTER TABLE access_records ADD CONSTRAINT access_records_unlocked_by_integration_key_id_foreign FOREIGN KEY (unlocked_by_integration_key_id) REFERENCES integration_keys (id)');
        DB::statement('ALTER TABLE access_records DROP CONSTRAINT access_records_unlock_names_its_event_and_end');
        DB::statement("ALTER TABLE access_records ADD CONSTRAINT access_records_unlock_names_its_event_and_end CHECK ((unlocked_until IS NOT NULL) = (action = 'unlock') AND (event_id IS NULL OR action = 'unlock') AND (unlocked_by_person_id IS NULL OR action = 'unlock') AND (unlocked_by_integration_key_id IS NULL OR action = 'unlock'))");
        DB::statement('DROP INDEX access_records_one_unlock_entry');
        DB::statement("CREATE UNIQUE INDEX access_records_one_unlock_entry ON access_records (integration_key_id, tool_id, area_id, event_id, unlocked_by_person_id, unlocked_by_integration_key_id, unlocked_until) NULLS NOT DISTINCT WHERE action = 'unlock'");
        DB::statement('CREATE INDEX access_records_unlocked_by_person_id_index ON access_records (unlocked_by_person_id) WHERE unlocked_by_person_id IS NOT NULL');
    }
};
