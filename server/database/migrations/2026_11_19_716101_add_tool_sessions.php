<?php

/*
 * Tool sessions (docs/design.md ACC-9, ACC-8, ACC-24): a tool keeps how its sessions run, `session_mode`,
 * on only for a set time (`onOnly`) or on and off (`onAndOff`), and how long one runs, `session_seconds`,
 * from 60 to 86400. Every tool there already takes on and off and 14400 seconds as the columns are added,
 * and the columns keep no default, since a tool is always made with both. An area keeps neither.
 *
 * `tool_sessions`, a record, one row for each session an allowed access check opened at a tool: the tool,
 * the person, the integration key that opened it and so its hardware, the access record that opened it,
 * the mode copied from the tool at opening, the moment it started and the moment it ends by, its limit.
 * The end, its reason, when it was heard and the access record of a scan that ended it are null until an
 * end is heard. Nothing else is kept: never the credential or anything worked out from it, never how long
 * it lasted and never whether it is open, which are worked out from its start and its ends at each read.
 * The indexes find the open session of a tool and of a key, a person's sessions, and the list in its
 * order, newest first and then by public id compared byte by byte, which its collation makes the column's
 * own order. Like every record table, it has no default but its key and public id, and its references act on
 * nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Give a tool its two fields, and make the table of sessions.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE tools ADD COLUMN session_mode text NOT NULL DEFAULT 'onAndOff'");
        DB::statement('ALTER TABLE tools ALTER COLUMN session_mode DROP DEFAULT');
        DB::statement("ALTER TABLE tools ADD CONSTRAINT tools_session_mode_value CHECK (session_mode IN ('onOnly', 'onAndOff'))");
        DB::statement('ALTER TABLE tools ADD COLUMN session_seconds integer NOT NULL DEFAULT 14400');
        DB::statement('ALTER TABLE tools ALTER COLUMN session_seconds DROP DEFAULT');
        DB::statement('ALTER TABLE tools ADD CONSTRAINT tools_session_seconds_range CHECK (session_seconds BETWEEN 60 AND 86400)');

        Schema::create('tool_sessions', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->collation('C')->unique();
            $table->foreignId('tool_id')->constrained('tools');
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('integration_key_id')->constrained('integration_keys');
            $table->foreignId('opened_by_access_record_id')->constrained('access_records');
            $table->text('mode');
            $table->timestampTz('started_at', 6);
            $table->timestampTz('ends_by', 6);
            $table->timestampTz('ended_at', 6)->nullable();
            $table->text('end_reason')->nullable();
            $table->timestampTz('end_reported_at', 6)->nullable();
            $table->foreignId('ended_by_access_record_id')->nullable()->constrained('access_records');
            $table->timestampsTz(6);

            $table->index('person_id');
        });
        DB::statement("ALTER TABLE tool_sessions ADD CONSTRAINT tool_sessions_mode_value CHECK (mode IN ('onOnly', 'onAndOff'))");
        DB::statement("ALTER TABLE tool_sessions ADD CONSTRAINT tool_sessions_end_reason_value CHECK (end_reason IN ('done', 'scannedOff', 'timeUp', 'idle', 'stopped'))");
        DB::statement('ALTER TABLE tool_sessions ADD CONSTRAINT tool_sessions_end_whole CHECK ((ended_at IS NULL) = (end_reason IS NULL) AND (ended_at IS NULL) = (end_reported_at IS NULL))');
        DB::statement('ALTER TABLE tool_sessions ADD CONSTRAINT tool_sessions_ends_after_start CHECK (ends_by > started_at AND (ended_at IS NULL OR ended_at >= started_at))');
        DB::statement('CREATE INDEX tool_sessions_open_by_tool ON tool_sessions (tool_id) WHERE ended_at IS NULL');
        DB::statement('CREATE INDEX tool_sessions_open_by_key ON tool_sessions (integration_key_id) WHERE ended_at IS NULL');
        DB::statement('CREATE INDEX tool_sessions_list_order ON tool_sessions (started_at DESC, public_id)');
    }
};
