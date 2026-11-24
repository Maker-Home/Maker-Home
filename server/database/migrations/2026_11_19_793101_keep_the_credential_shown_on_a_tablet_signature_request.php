<?php

/*
 * The type of credential a person showed at a check-in tablet, pointed at a class or not, to be asked to sign
 * what its place requires (docs/design.md HW-12, AGR-6): a badge or a class pass, never the credential
 * itself. Null for every other signature request. A request that keeps one was made by the tablet's key,
 * for a person, with no check-in.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the type of credential shown, held to the two a tablet takes and to a request a key made with no
     * check-in.
     */
    public function up(): void
    {
        Schema::table('signature_requests', function (Blueprint $requests): void {
            $requests->text('credential_type')->nullable();
        });
        DB::statement("ALTER TABLE signature_requests ADD CONSTRAINT signature_requests_credential_type CHECK (credential_type IS NULL OR credential_type IN ('badge', 'classPass'))");
        DB::statement('ALTER TABLE signature_requests ADD CONSTRAINT signature_requests_credential_type_at_hardware CHECK (credential_type IS NULL OR (event_check_in_id IS NULL AND made_by_integration_key_id IS NOT NULL))');
    }
};
