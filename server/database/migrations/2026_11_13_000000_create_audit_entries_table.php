<?php

/*
 * The audit trail (docs/design.md AUD-1, AUD-6): one row for each change to a record, written by the
 * audit path just before the change's transaction commits, each chained to the one before by its
 * fingerprint. Entries are only ever added. The application's write guard refuses any other write, and
 * the database refuses it too: a trigger that only refuses stops every UPDATE, DELETE and TRUNCATE of the
 * table, whoever sends it. Every id in an entry is a public id, never a row key: of people, keys,
 * requests, the record itself and the records its fields refer to; so an entry outlives what it names.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table, its indexes and the refusing trigger.
     */
    public function up(): void
    {
        Schema::create('audit_entries', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->bigInteger('sequence')->unique();
            $table->timestampTz('created_at', 6);
            $table->text('kind');
            $table->text('action');
            $table->text('actor_origin');
            $table->text('actor_kind');
            $table->text('actor_person_id')->nullable();
            $table->text('actor_integration_key_id')->nullable();
            $table->text('for_person_id')->nullable();
            $table->text('cause')->nullable();
            $table->text('credential_kind');
            $table->text('credential_scope')->nullable();
            $table->text('operation_id')->nullable();
            $table->text('request_id')->nullable();
            $table->text('host')->nullable();
            $table->text('system_account')->nullable();
            $table->text('record_kind');
            $table->text('record_public_id');
            $table->text('record_table');
            $table->jsonb('changes');
            $table->text('stated_address')->nullable();
            $table->text('connection_address')->nullable();
            $table->text('address_vouched_by');
            $table->text('vouching_integration_key_id')->nullable();
            $table->text('previous_fingerprint');
            $table->text('fingerprint');

            $table->index(['record_kind', 'record_public_id', 'sequence']);
            $table->index(['actor_person_id', 'sequence']);
            $table->index(['for_person_id', 'sequence']);
            $table->index(['actor_integration_key_id', 'sequence']);
            $table->index('request_id');
            $table->index('created_at');
        });
        DB::statement('ALTER TABLE audit_entries ADD CONSTRAINT audit_entries_sequence_positive CHECK (sequence > 0)');

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION audit_refuse_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'The audit table % is only ever added to (AUD-6).', TG_TABLE_NAME
                    USING ERRCODE = 'insufficient_privilege';
            END
            $$;
            CREATE TRIGGER audit_entries_only_added BEFORE UPDATE OR DELETE ON audit_entries
                FOR EACH STATEMENT EXECUTE FUNCTION audit_refuse_change();
            CREATE TRIGGER audit_entries_never_truncated BEFORE TRUNCATE ON audit_entries
                FOR EACH STATEMENT EXECUTE FUNCTION audit_refuse_change();
            SQL);
    }
};
