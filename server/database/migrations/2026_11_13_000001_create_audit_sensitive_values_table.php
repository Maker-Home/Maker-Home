<?php

/*
 * The values the audit trail keeps apart from its entries (docs/design.md AUD-8, AUD-9): a sensitive
 * field's before and after, encrypted through the keyring, one row for each field of each entry. The
 * entry holds only the row's public id, so the row can be removed when a person's details must be
 * deleted and no fingerprint breaks. A row is added or removed, never changed: the database refuses an
 * UPDATE or a TRUNCATE.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table and the refusing triggers.
     */
    public function up(): void
    {
        Schema::create('audit_sensitive_values', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('audit_entry_id')->constrained('audit_entries');
            $table->text('record_kind');
            $table->text('record_public_id');
            $table->text('field');
            $table->text('encrypted_values');

            $table->index(['record_kind', 'record_public_id']);
        });

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER audit_sensitive_values_never_changed BEFORE UPDATE ON audit_sensitive_values
                FOR EACH STATEMENT EXECUTE FUNCTION audit_refuse_change();
            CREATE TRIGGER audit_sensitive_values_never_truncated BEFORE TRUNCATE ON audit_sensitive_values
                FOR EACH STATEMENT EXECUTE FUNCTION audit_refuse_change();
            SQL);
    }
};
