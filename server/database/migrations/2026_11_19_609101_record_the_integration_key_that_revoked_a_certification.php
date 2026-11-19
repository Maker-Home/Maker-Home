<?php

/*
 * The integration key that revoked a certification (docs/design.md CERT-3, API-22): a key given the
 * permission revokes a holding, and the holding records the key as who revoked it. The table gains
 * `revoked_by_integration_key_id`, the key, null for a revocation a person made or one by nobody on record,
 * and while the holding is not revoked. A check holds that at most one of the two is set.
 * `certification_holdings_revocation_whole` is made again: a holding not revoked names neither. Every row
 * on file keeps its person and names no key. No foreign key acts (R51). Safe to run again.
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
        if (! Schema::hasColumn('certification_holdings', 'revoked_by_integration_key_id')) {
            Schema::table('certification_holdings', function (Blueprint $table): void {
                $table->foreignId('revoked_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('revoked_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE certification_holdings DROP CONSTRAINT IF EXISTS certification_holdings_one_revoked_by');
        DB::statement('ALTER TABLE certification_holdings ADD CONSTRAINT certification_holdings_one_revoked_by CHECK (revoked_by_person_id IS NULL OR revoked_by_integration_key_id IS NULL)');
        DB::statement('ALTER TABLE certification_holdings DROP CONSTRAINT IF EXISTS certification_holdings_revocation_whole');
        DB::statement('ALTER TABLE certification_holdings ADD CONSTRAINT certification_holdings_revocation_whole CHECK ((revoked_at IS NULL) = (revocation_reason IS NULL) AND (revoked_at IS NOT NULL OR (revoked_by_person_id IS NULL AND revoked_by_integration_key_id IS NULL)))');
    }
};
