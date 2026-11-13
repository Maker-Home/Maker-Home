<?php

/*
 * A provider's own store gets a place for a secret (docs/design.md INT-6, SEC-4, AUD-9): a value it must
 * keep between calls that is a credential, such as a renewal value an outside service rotates.
 *
 * provider_store_entries.encrypted_value holds such a value, encrypted through the keyring, and the audit
 * trail says it changed and never holds it; value is then null. Exactly one of the two holds an entry.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column.
     */
    public function up(): void
    {
        Schema::table('provider_store_entries', function (Blueprint $table): void {
            $table->text('encrypted_value')->nullable();
            $table->jsonb('value')->nullable()->change();
        });
        DB::statement('ALTER TABLE provider_store_entries ADD CONSTRAINT provider_store_entries_one_value CHECK ((value IS NULL) <> (encrypted_value IS NULL))');
    }
};
